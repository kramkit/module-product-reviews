<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Media;

use KramKit\ProductReviews\Model\Settings;
use KramKit\ProductReviews\Model\StoreAccess;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Indexer\CacheContextFactory;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Review\Model\Review;

class Contributions
{
    public const RIGHTS_VERSION = 1;
    public const MAX_PER_REVIEW = 3;
    private const MAX_PER_CUSTOMER = 30;
    private const UPLOAD_WINDOW = 600;
    private const UPLOAD_ATTEMPTS = 5;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Scope $scope,
        private readonly Prompts $prompts,
        private readonly Captions $captions,
        private readonly Processor $processor,
        private readonly StoreAccess $storeAccess,
        private readonly LockManagerInterface $locks,
        private readonly CacheInterface $cache,
        private readonly Settings $settings,
        private readonly CacheContextFactory $cacheContextFactory,
        private readonly ManagerInterface $events
    ) {
    }

    public function upload(
        int $reviewId,
        int $productId,
        int $storeId,
        int $customerId,
        string $source,
        string $caption,
        string $captions,
        bool $rightsConfirmed
    ): int {
        $this->assertOwnership($reviewId, $productId, $storeId, $customerId);
        $this->assertEnabled($storeId);
        if (!$rightsConfirmed) {
            throw new LocalizedException(__('Confirm that you can share the file and grant permission to display it.'));
        }
        Prompts::checkText($caption, 300);

        $lock = 'kk_reviews_media_processing';
        if (!$this->locks->lock($lock, 0)) {
            throw new LocalizedException(__('Media processing is busy. Wait a moment and try your upload again.'));
        }
        try {
            $this->countAttempt($customerId, $storeId);
            $this->assertQuota($reviewId, $storeId, $customerId);
            $rendition = $this->processor->process($source);
            $text = $rendition['kind'] === 'video'
                ? $this->captions->prepare($captions, $rendition['duration'])
                : ['transcript' => null, 'track' => null];
            return $this->transaction(function (AdapterInterface $connection) use (
                $reviewId,
                $productId,
                $storeId,
                $customerId,
                $caption,
                $rendition,
                $text
            ): int {
                $this->assertOwnership($reviewId, $productId, $storeId, $customerId, true);
                $this->assertQuota($reviewId, $storeId, $customerId);
                $table = $this->resource->getTableName(Scope::MEDIA);
                $connection->insert($table, [
                    'review_id' => $reviewId,
                    'product_id' => $productId,
                    'store_id' => $storeId,
                    'customer_id' => $customerId,
                    'kind' => $rendition['kind'],
                    'caption' => $caption,
                    'captions' => $text['track'],
                    'transcript' => $text['transcript'],
                    'rights_version' => self::RIGHTS_VERSION,
                    'rendition' => $rendition['content']
                ]);
                return (int)$connection->lastInsertId($table);
            });
        } finally {
            $this->locks->unlock($lock);
        }
    }

    public function respond(
        int $reviewId,
        ProductInterface $product,
        int $storeId,
        int $customerId,
        string $prompt,
        string $response,
        string $unit,
        int $revision
    ): int {
        $productId = (int)$product->getId();
        $this->assertEnabled($storeId);
        if (!in_array($prompt, $this->prompts->forProduct($product, $storeId), true)) {
            throw new LocalizedException(__('This prompt is unavailable for the product.'));
        }
        $this->prompts->validate($prompt, $response, $unit);
        $result = $this->transaction(function (AdapterInterface $connection) use (
            $reviewId,
            $productId,
            $storeId,
            $customerId,
            $prompt,
            $response,
            $unit,
            $revision
        ): array {
            $this->assertOwnership($reviewId, $productId, $storeId, $customerId, true);
            $table = $this->resource->getTableName(Scope::PROMPTS);
            $row = $connection->fetchRow($connection->select()->from($table)
                ->where('review_id = ?', $reviewId)->where('store_id = ?', $storeId)
                ->where('prompt = ?', $prompt)->forUpdate());
            $values = ['response' => $response, 'unit' => $unit, 'status' => 'pending'];
            if (!$row && $revision === 0) {
                $connection->insert($table, $values + [
                    'review_id' => $reviewId,
                    'product_id' => $productId,
                    'store_id' => $storeId,
                    'customer_id' => $customerId,
                    'prompt' => $prompt
                ]);
                return [(int)$connection->lastInsertId($table), false];
            }
            if (!$row || (int)$row['revision'] !== $revision || (int)$row['customer_id'] !== $customerId) {
                $this->stale();
            }

            if ($row['response'] === $response && $row['unit'] === $unit
                && in_array($row['status'], ['pending', 'published'], true)
            ) {
                return [(int)$row['prompt_id'], false];
            }
            $id = (int)$row['prompt_id'];
            $connection->update($table, $values + ['revision' => $revision + 1], ['prompt_id = ?' => $id]);
            $this->record($connection, 'prompt', $id, $row, $revision + 1, 'pending', null, 'Customer revision');
            return [$id, $row['status'] === 'published'];
        });
        if ($result[1]) {
            $this->invalidate($productId, $storeId);
        }
        return $result[0];
    }

    public function withdraw(
        string $type,
        int $id,
        int $revision,
        int $reviewId,
        int $productId,
        int $storeId,
        int $customerId
    ): void {
        $row = $this->transaction(function (AdapterInterface $connection) use (
            $type,
            $id,
            $revision,
            $reviewId,
            $productId,
            $storeId,
            $customerId
        ): array {
            $this->assertOwnership($reviewId, $productId, $storeId, $customerId, true);
            $row = $this->getItem($connection, $type, $id);
            if (!$row || (int)$row['review_id'] !== $reviewId || (int)$row['customer_id'] !== $customerId
                || (int)$row['store_id'] !== $storeId || (int)$row['product_id'] !== $productId
                || (int)$row['revision'] !== $revision || $row['status'] === 'withdrawn'
            ) {
                $this->stale();
            }
            $this->decide($connection, $type, $id, $row, 'withdrawn', null, 'Customer withdrawal');
            return $row;
        });
        if ($row['status'] === 'published') {
            $this->invalidate($productId, $storeId);
        }
    }

    public function moderate(string $type, int $id, int $revision, string $status, string $reason, int $adminId): void
    {
        if ($adminId < 1 || !in_array($status, ['published', 'declined', 'withdrawn'], true)) {
            throw new LocalizedException(__('Choose a moderation decision.'));
        }
        if ($status !== 'published') {
            Prompts::checkText($reason, 240);
        }
        $row = $this->transaction(function (AdapterInterface $connection) use (
            $type,
            $id,
            $revision,
            $status,
            $reason,
            $adminId
        ): array {
            $row = $this->getItem($connection, $type, $id);
            if (!$row || !$this->storeAccess->allowed((int)$row['store_id'])
                || (int)$row['revision'] !== $revision
                || !in_array($row['status'], ['pending', 'published'], true) || $row['status'] === $status
                || ($status === 'declined' && $row['status'] !== 'pending')
            ) {
                $this->stale();
            }
            if ($status === 'published') {
                $this->assertEnabled((int)$row['store_id']);
                $native = $this->scope->ownedReviews(
                    (int)$row['product_id'],
                    (int)$row['store_id'],
                    (int)$row['customer_id']
                )->where('native.review_id = ?', (int)$row['review_id'])
                    ->where('native.status_id = ?', Review::STATUS_APPROVED)->limit(1);
                if (!$connection->fetchOne($native) || ($type === 'media' && !$row['can_publish'])) {
                    throw new LocalizedException(__('Approve the native review in this store before publishing its contribution.'));
                }
            }
            $this->decide($connection, $type, $id, $row, $status, $adminId, $status === 'published' ? '' : $reason);
            return $row;
        });

        if ($status === 'published' || $row['status'] === 'published') {
            $this->invalidate((int)$row['product_id'], (int)$row['store_id']);
        }
    }

    private function getItem(AdapterInterface $connection, string $type, int $id): array|false
    {
        [$table, $idColumn] = $this->table($type);
        $columns = ['review_id', 'product_id', 'store_id', 'customer_id', 'revision', 'status'];
        $columns += $type === 'media'
            ? ['can_publish' => new \Magento\Framework\DB\Sql\Expression('rendition IS NOT NULL AND rights_version > 0')]
            : [];
        if ($type === 'prompt') {
            $columns[] = 'response';
            $columns[] = 'unit';
        }
        return $connection->fetchRow($connection->select()->from($table, $columns)
            ->where($idColumn . ' = ?', $id)->forUpdate());
    }

    private function decide(
        AdapterInterface $connection,
        string $type,
        int $id,
        array $row,
        string $status,
        ?int $adminId,
        string $reason
    ): void {
        [$table, $idColumn] = $this->table($type);
        $revision = (int)$row['revision'] + 1;
        $values = ['revision' => $revision, 'status' => $status];
        if (in_array($status, ['withdrawn', 'declined'], true)) {
            $values += $type === 'media'
                ? ['rendition' => null, 'captions' => null, 'transcript' => null, 'caption' => '']
                : ['response' => '', 'unit' => ''];
        }
        $connection->update($table, $values, [$idColumn . ' = ?' => $id]);
        $this->record($connection, $type, $id, $row, $revision, $status, $adminId, $reason);
    }

    private function record(
        AdapterInterface $connection,
        string $type,
        int $id,
        array $row,
        int $revision,
        string $status,
        ?int $adminId,
        string $reason
    ): void {
        $connection->insert($this->resource->getTableName(Scope::AUDIT), [
            'review_id' => $row['review_id'],
            'store_id' => $row['store_id'],
            'item_type' => $type,
            'item_id' => $id,
            'revision' => $revision,
            'status' => $status,
            'admin_id' => $adminId,
            'reason' => $reason
        ]);
    }

    private function countAttempt(int $customerId, int $storeId): void
    {
        $key = 'kk_media_' . $customerId . '_' . $storeId . '_' . intdiv(time(), self::UPLOAD_WINDOW);
        $attempts = (int)$this->cache->load($key);
        if ($attempts >= self::UPLOAD_ATTEMPTS) {
            throw new LocalizedException(__('Too many upload attempts. Try again in ten minutes.'));
        }
        if (!$this->cache->save((string)($attempts + 1), $key, [], self::UPLOAD_WINDOW)) {
            throw new LocalizedException(__('Media processing is temporarily unavailable.'));
        }
    }

    private function assertQuota(int $reviewId, int $storeId, int $customerId): void
    {
        $connection = $this->resource->getConnection();
        $rows = $connection->select()->from($this->resource->getTableName(Scope::MEDIA), ['review_id'])
            ->where('store_id = ?', $storeId)->where('customer_id = ?', $customerId)
            ->where('status IN (?)', ['pending', 'published'])->limit(self::MAX_PER_CUSTOMER);
        $ids = array_map('intval', $connection->fetchCol($rows));
        if (count($ids) >= self::MAX_PER_CUSTOMER) {
            throw new LocalizedException(__('Withdraw an existing upload in this store before adding another.'));
        }
        if (count(array_filter($ids, static fn (int $id): bool => $id === $reviewId)) >= self::MAX_PER_REVIEW) {
            throw new LocalizedException(__('Each review can have up to %1 uploads. Withdraw one before adding another.', self::MAX_PER_REVIEW));
        }
    }

    private function assertOwnership(int $reviewId, int $productId, int $storeId, int $customerId, bool $lock = false): void
    {
        if (!$this->scope->owns($reviewId, $productId, $storeId, $customerId, $lock)) {
            throw new LocalizedException(__('This review is unavailable in your account and store.'));
        }
    }

    private function assertEnabled(int $storeId): void
    {
        if (!$this->scope->enabled($storeId)) {
            throw new LocalizedException(__('Review contributions are unavailable in this store.'));
        }
    }

    private function table(string $type): array
    {
        return match ($type) {
            'media' => [$this->resource->getTableName(Scope::MEDIA), 'media_id'],
            'prompt' => [$this->resource->getTableName(Scope::PROMPTS), 'prompt_id'],
            default => throw new LocalizedException(__('Choose a contribution.'))
        };
    }

    private function invalidate(int $productId, int $storeId): void
    {
        $context = $this->cacheContextFactory->create();
        $context->registerTags([$this->settings->productTag($productId, $storeId)]);
        $this->events->dispatch('clean_cache_by_tags', ['object' => $context]);
    }

    private function transaction(callable $run): mixed
    {
        $connection = $this->resource->getConnection();
        $connection->beginTransaction();
        try {
            $result = $run($connection);
            $connection->commit();
            return $result;
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }
    }

    private function stale(): never
    {
        throw new LocalizedException(__('This contribution changed or is unavailable. Refresh and try again.'));
    }
}
