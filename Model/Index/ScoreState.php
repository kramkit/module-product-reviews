<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Index;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;

class ScoreState
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /** @return array<string, mixed> */
    public function get(int $storeId): array
    {
        $db = $this->resource->getConnection();
        return $db->fetchRow($db->select()->from($this->stateTable())
            ->where('store_id = ?', $storeId)) ?: ['active_build' => null, 'revision' => 0, 'built_at' => null];
    }

    public function ensure(int $storeId): void
    {
        $db = $this->resource->getConnection();
        $db->insertOnDuplicate($this->stateTable(), ['store_id' => $storeId], ['store_id']);
    }

    public function invalidate(): void
    {
        $this->resource->getConnection()->update($this->stateTable(), [
            'active_build' => null,
            'revision' => new Expression('revision + 1'),
        ]);
    }

    public function publish(int $storeId, int $revision, string $build, ?string $topics = null): bool
    {
        return (bool)$this->resource->getConnection()->update($this->stateTable(), [
            'active_build' => $build,
            'topic_fingerprint' => $topics,
            'built_at' => gmdate('Y-m-d H:i:s'),
        ], ['store_id = ?' => $storeId, 'revision = ?' => $revision]);
    }

    public function stateTable(): string
    {
        return $this->resource->getTableName('kramkit_review_score_state');
    }

    public function scoreTable(): string
    {
        return $this->resource->getTableName('kramkit_review_score');
    }
}
