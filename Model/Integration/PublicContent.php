<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Integration;

use Generator;
use InvalidArgumentException;
use KramKit\ProductReviews\Model\Migration\Export;
use KramKit\ProductReviews\Model\Questions;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Helper\Product as ProductHelper;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Review\Model\Review\Config as ReviewConfig;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\ScopeInterface;

class PublicContent
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ScopeConfigInterface $config,
        private readonly Export $export,
        private readonly ProductRepositoryInterface $products,
        private readonly ProductHelper $productHelper
    ) {
    }

    public function reviews(StoreInterface $store, ?string $reviewId = null): Generator
    {
        if (!$this->config->isSetFlag(ReviewConfig::XML_PATH_REVIEW_ACTIVE, ScopeInterface::SCOPE_STORE, $store->getCode())) {
            return;
        }

        $db = $this->resource->getConnection();
        $proof = $this->resource->getTableName('kramkit_review_invitation_proof');
        foreach ($this->export->rows($store, 'magento-native', $reviewId, approvedOnly: true) as $row) {
            if ($row['native_status'] !== 'approved' || $row['provenance'] !== 'magento_native'
                || !$this->isPublicProduct((int)$row['product_id'], $store)
            ) {
                continue;
            }
            $votes = array_column($row['public_votes'], 'value');
            $disclosure = $db->fetchOne($db->select()->from($proof, ['incentive_disclosure'])
                ->where('review_id = ?', $row['native_review_id']));
            yield [
                'review_id' => $row['native_review_id'],
                'product_id' => (int)$row['product_id'],
                'sku' => (string)$row['sku'],
                'title' => $row['title'],
                'detail' => $row['detail'],
                'created_at' => $row['created_at'],
                'stars' => $votes ? (int)round(array_sum($votes) / count($votes)) : null,
                'disclosure' => (string)$disclosure
            ];
        }
    }

    public function answer(StoreInterface $store, int $questionId): array
    {
        $code = $store->getCode();
        $db = $this->resource->getConnection();
        $row = $db->fetchRow($db->select()
            ->from($this->resource->getTableName(Questions::TABLE), ['product_id', 'question', 'answer', 'revision'])
            ->where('question_id = ?', $questionId)->where('store_id = ?', (int)$store->getId())
            ->where('status = ?', 'published')->where('is_private = ?', 0)->where('answer IS NOT NULL'));
        if (!$row || !$this->config->isSetFlag('kramkit_reviews/general/enabled', ScopeInterface::SCOPE_STORE, $code)
            || !$this->isPublicProduct((int)$row['product_id'], $store)
        ) {
            throw new InvalidArgumentException('Choose an approved public store answer for this store view.');
        }
        return [
            'question_id' => $questionId,
            'product_id' => (int)$row['product_id'],
            'revision' => (int)$row['revision'],
            'locale' => (string)$this->config->getValue('general/locale/code', ScopeInterface::SCOPE_STORE, $code),
            'question' => $row['question'],
            'answer' => $row['answer']
        ];
    }

    private function isPublicProduct(int $productId, StoreInterface $store): bool
    {
        try {
            $product = $this->products->getById($productId, false, (int)$store->getId());
            return $this->productHelper->canShow($product)
                && in_array((int)$store->getWebsiteId(), array_map('intval', $product->getWebsiteIds()), true);
        } catch (NoSuchEntityException) {
            return false;
        }
    }
}
