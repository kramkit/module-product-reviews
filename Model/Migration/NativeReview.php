<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Migration;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\ProductReviews\Model\Index\ScoreState;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\ManagerInterface;
use Magento\Review\Model\ResourceModel\Rating\Option;
use Magento\Review\Model\ResourceModel\Review as ReviewResource;
use Magento\Review\Model\Review;
use Magento\Review\Model\ReviewFactory;
use RuntimeException;

class NativeReview
{
    private const NATIVE_TABLES = [
        'review' => 'review_id', 'review_detail' => 'detail_id',
        'review_store' => 'store_id', 'rating_option_vote' => 'vote_id',
    ];

    private const DEPENDENCIES = [
        'kramkit_review_invitation_proof', 'kramkit_review_vote', 'kramkit_review_staff',
        'kramkit_review_report', 'kramkit_review_media', 'kramkit_review_prompt', 'kramkit_review_media_audit',
    ];

    private ?array $dependencies = null;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ReviewFactory $reviews,
        private readonly ReviewResource $reviewResource,
        private readonly Option $ratingResource,
        private readonly ManagerInterface $events,
        private readonly PrivateFiles $files,
        private readonly ScoreState $scoreState
    ) {
    }

    /**
     * Write the native shape in the caller's transaction. Native save assigns a new creation date.
     */
    public function insert(array $review, array $target): string
    {
        $connection = $this->resource->getConnection();
        $entityId = $this->entityId();
        $date = new DateTimeImmutable($review['created_at']);
        $connection->insert($this->table('review'), [
            'created_at' => $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'entity_id' => $entityId,
            'entity_pk_value' => $target['product_id'],
            'status_id' => Normalize::STATUSES[$review['status']],
        ]);
        $id = (string)$connection->lastInsertId($this->table('review'));
        $connection->insert($this->table('review_detail'), [
            'review_id' => $id,
            'store_id' => $target['store_id'],
            'title' => $review['title'],
            'detail' => $review['detail'],
            'nickname' => $review['nickname'],
            'customer_id' => null,
        ]);
        $connection->insertMultiple($this->table('review_store'), [
            ['review_id' => $id, 'store_id' => 0],
            ['review_id' => $id, 'store_id' => $target['store_id']],
        ]);
        foreach ($target['votes'] as $vote) {
            $connection->insert($this->table('rating_option_vote'), [
                'option_id' => (int)$vote['option_id'],
                'remote_ip' => '',
                'remote_ip_long' => 0,
                'customer_id' => null,
                'entity_pk_value' => $target['product_id'],
                'rating_id' => (int)$vote['rating_id'],
                'review_id' => $id,
                'percent' => (int)$vote['value'] * 20,
                'value' => (int)$vote['value'],
            ]);
        }
        // Direct migration writes bypass Magento's review model observers.
        $this->scoreState->invalidate();
        $this->aggregate($target['product_id'], $entityId, array_column($target['votes'], 'rating_id'));
        return $id;
    }

    public function snapshot(string $id, bool $lock): array
    {
        $connection = $this->resource->getConnection();
        $snapshot = [];
        foreach (self::NATIVE_TABLES as $table => $order) {
            $select = $connection->select()->from($this->table($table))
                ->where('review_id = ?', $id)->order($order)->forUpdate($lock);
            $snapshot[$table] = $connection->fetchAll($select);
        }
        return $snapshot;
    }

    public function hash(array $snapshot): string
    {
        return hash('sha256', $this->files->json($snapshot));
    }

    public function dependent(string $id): bool
    {
        $connection = $this->resource->getConnection();
        foreach ($this->dependencyColumns() as [$table, $column]) {
            $select = $connection->select()->from($table, $column)
                ->where($connection->quoteIdentifier($column) . ' = ?', $id)->limit(1)->forUpdate();
            if ($connection->fetchOne($select) !== false) {
                return true;
            }
        }
        return false;
    }

    public function delete(string $id, array $snapshot): int
    {
        $connection = $this->resource->getConnection();
        $base = $snapshot['review'][0];
        $productId = (int)$base['entity_pk_value'];
        $connection->delete($this->table('review'), ['review_id = ?' => $id]);
        $this->scoreState->invalidate();
        $this->aggregate($productId, (int)$base['entity_id'], array_column($snapshot['rating_option_vote'], 'rating_id'));
        return $productId;
    }

    public function refresh(int $productId): void
    {
        $model = $this->reviews->create()->setEntityPkValue($productId);
        $this->events->dispatch('clean_cache_by_tags', ['object' => $model]);
    }

    public function entityId(): int
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()->from($this->table('review_entity'), 'entity_id')->where('entity_code = ?', 'product');
        $entityId = (int)$connection->fetchOne($select);
        if ($entityId < 1) {
            throw new RuntimeException('Magento’s native product review entity is unavailable.');
        }
        return $entityId;
    }

    private function aggregate(int $productId, int $entityId, array $ratingIds): void
    {
        foreach (array_unique($ratingIds) as $ratingId) {
            $this->ratingResource->aggregateEntityByRatingId((int)$ratingId, $productId);
        }
        $this->reviewResource->aggregate($this->reviews->create()
            ->setEntityId($entityId)->setEntityPkValue($productId));
    }

    private function dependencyColumns(): array
    {
        if ($this->dependencies !== null) {
            return $this->dependencies;
        }
        $connection = $this->resource->getConnection();
        $known = [];
        foreach (self::DEPENDENCIES as $table) {
            $name = $this->table($table);
            if ($connection->isTableExists($name)) {
                $known[$name . '.review_id'] = [$name, 'review_id'];
            }
        }
        $native = array_map($this->table(...), array_keys(self::NATIVE_TABLES));
        $native[] = $this->table('kramkit_review_import');
        // The derived score follows its native review through ON DELETE CASCADE.
        $native[] = $this->scoreState->scoreTable();
        $foreignKeys = $connection->fetchAll(
            'SELECT TABLE_NAME, COLUMN_NAME FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_SCHEMA = DATABASE()'
            . ' AND REFERENCED_TABLE_NAME = ? AND REFERENCED_COLUMN_NAME = ?',
            [$this->table('review'), 'review_id']
        );
        foreach ($foreignKeys as $foreignKey) {
            $table = $foreignKey['TABLE_NAME'];
            $column = $foreignKey['COLUMN_NAME'];
            if (!in_array($table, $native, true)) {
                $known[$table . '.' . $column] = [$table, $column];
            }
        }
        return $this->dependencies = array_values($known);
    }

    private function table(string $name): string
    {
        return $this->resource->getTableName($name);
    }
}
