<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Recommendations;

use KramKit\ProductReviews\Model\StoreAccess;
use KramKit\ProductReviews\Model\Topics\Configuration;
use Magento\Backend\Model\Auth\Session;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Helper\Product as ProductHelper;
use Magento\Catalog\Model\Product\Attribute\Backend\Sku;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DB\Adapter\DeadlockException;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\DB\Adapter\LockWaitException;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Review\Model\Review\Config as ReviewConfig;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Service
{
    public const ADMIN_RESOURCE = 'KramKit_ProductReviews::recommendations';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreAccess $access,
        private readonly AuthorizationInterface $authorization,
        private readonly Session $adminSession,
        private readonly StoreManagerInterface $stores,
        private readonly ProductRepositoryInterface $products,
        private readonly ProductHelper $productHelper,
        private readonly Sources $sources,
        private readonly Ranker $ranker,
        private readonly TopicSettings $settings,
        private readonly Configuration $configuration,
        private readonly EncryptorInterface $encryptor,
        private readonly SerializerInterface $serializer,
        private readonly LoggerInterface $logger
    ) {
    }

    public function preview(int $storeId, string $sku): array
    {
        [$store, $productId] = $this->scope($storeId, $sku);
        return $this->snapshot($store, $productId, $sku, $this->settings->read($store, false));
    }

    /** @param list<string> $selected */
    public function approve(int $storeId, string $sku, string $revision, array $selected): int
    {
        [$store, $productId] = $this->scope($storeId, $sku);
        if (!$selected || count($selected) > Configuration::MAX_TOPICS || !array_is_list($selected)
            || !preg_match('/\A[a-f0-9]{64}\z/', $revision)
        ) {
            throw new LocalizedException(__('Select topics from the current recommendations.'));
        }
        $ids = [];
        foreach ($selected as $id) {
            if (!is_string($id) || !preg_match('/\A[a-f0-9]{64}\z/', $id) || isset($ids[$id])) {
                throw new LocalizedException(__('Select topics from the current recommendations.'));
            }
            $ids[$id] = true;
        }

        $db = $this->resource->getConnection();
        if ($db->getTransactionLevel()) {
            throw new LocalizedException(__('Topic approval requires a separate save. Refresh the recommendations and try again.'));
        }
        $db->beginTransaction();
        try {
            $state = $this->settings->read($store, true);
            if ($state['locked']) {
                throw new LocalizedException(__('Product Discussion Topics is managed through deployment configuration.'));
            }
            $preview = $this->snapshot($store, $productId, $sku, $state, true);
            if (!hash_equals($preview['revision'], $revision)) {
                throw new LocalizedException(__('The topic settings or source material changed. Review the current recommendations.'));
            }
            if (count($ids) > $preview['available']) {
                throw new LocalizedException(__('Only %1 more topics fit in this store view.', $preview['available']));
            }

            $lines = [];
            foreach ($preview['topics'] as $topic) {
                if (isset($ids[$topic['id']])) {
                    $lines[] = $topic['label'] . ' | ' . $topic['term'];
                }
            }
            if (count($lines) !== count($ids)) {
                throw new LocalizedException(__('Select topics from the current recommendations.'));
            }

            $existing = (string)$state['values'][TopicSettings::TOPICS];
            $value = ($existing === '' ? '' : $existing . "\n") . implode("\n", $lines);
            $this->configuration->parse($value);
            $this->settings->write($storeId, $state['overridden'], $value);
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            if ($error instanceof DuplicateException || $error instanceof DeadlockException
                || $error instanceof LockWaitException
            ) {
                throw new LocalizedException(__('The source or configuration is being updated. Review the current recommendations.'));
            }
            throw $error;
        }

        try {
            $this->settings->refresh($store);
        } catch (\Throwable $error) {
            $this->logger->critical('The product discussion topic cache refresh failed.', ['exception' => $error]);
            throw new RefreshException(__('The topics were saved. Refresh the configuration and full-page caches in Cache Management.'));
        }
        return count($lines);
    }

    /** @return array{0: StoreInterface, 1: int} */
    private function scope(int $storeId, string $sku): array
    {
        if (!$this->authorization->isAllowed(self::ADMIN_RESOURCE) || !$this->access->allowed($storeId)) {
            throw new LocalizedException(__('Select a store view you can manage.'));
        }
        $store = $this->stores->getStore($storeId);
        if (!$store->getIsActive()) {
            throw new LocalizedException(__('Select an active store view.'));
        }
        if ($sku === '' || strlen($sku) > Sku::SKU_MAX_LENGTH * 4 || !mb_check_encoding($sku, 'UTF-8')
            || mb_strlen($sku, 'UTF-8') > Sku::SKU_MAX_LENGTH || preg_match('/\p{Cc}/u', $sku)
        ) {
            throw new LocalizedException(__('Enter a valid product SKU.'));
        }

        try {
            $product = $this->products->get($sku, false, $storeId, true);
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('Choose an available product SKU in this store view.'));
        }
        if (!$this->productHelper->canShow($product)
            || !in_array((int)$store->getWebsiteId(), array_map('intval', $product->getWebsiteIds()), true)
        ) {
            throw new LocalizedException(__('Choose an available product SKU in this store view.'));
        }
        return [$store, (int)$product->getId()];
    }

    private function snapshot(StoreInterface $store, int $productId, string $sku, array $state, bool $lock = false): array
    {
        $values = $state['values'];
        $admin = $this->adminSession->getUser();
        $roles = trim((string)$values[TopicSettings::ROLES]);
        if (!$admin || !$admin->getId() || ($roles !== ''
            && !in_array((string)$admin->getRole()->getId(), array_map('trim', explode(',', $roles)), true))
        ) {
            throw new LocalizedException(__('Select a store view you can manage.'));
        }
        if (!$values[TopicSettings::ENABLED]) {
            throw new LocalizedException(__('Enable Product Reviews & Q&A for this store view to get recommendations.'));
        }

        $configured = $this->configuration->parse($values[TopicSettings::TOPICS]);
        $storeId = (int)$store->getId();
        $sources = $this->sources->read($productId, $storeId, (bool)$values[ReviewConfig::XML_PATH_REVIEW_ACTIVE], $lock);
        $topics = $this->ranker->rank($sources, $configured, (string)$values[TopicSettings::LOCALE]);
        return [
            'revision' => $this->encryptor->hash($this->serializer->serialize([
                (int)$admin->getId(), $storeId, $productId, $sku, $state, $sources, $topics,
            ])),
            'topics' => $topics,
            'configured' => $configured,
            'available' => max(0, Configuration::MAX_TOPICS - count($configured)),
            'locked' => $state['locked'],
            'inherited' => !$state['overridden'],
            'sample' => [
                'reviews' => count(array_filter($sources, static fn (array $source): bool => $source['kind'] === 'review')),
                'answers' => count(array_filter($sources, static fn (array $source): bool => $source['kind'] === 'answer')),
            ],
        ];
    }
}
