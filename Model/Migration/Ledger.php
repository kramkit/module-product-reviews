<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Migration;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Ddl\Table;

class Ledger
{
    public const TABLE = 'kramkit_review_import';

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function connection(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    public function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }

    public function find(string $key, bool $lock): array|false
    {
        $connection = $this->connection();
        return $connection->fetchRow(
            $connection->select()->from($this->table())->where('source_key = ?', $key)->forUpdate($lock)
        );
    }

    public function save(string $key, array $row, bool $exists): void
    {
        $connection = $this->connection();
        if ($exists) {
            $connection->update($this->table(), $row, ['source_key = ?' => $key]);
        } else {
            $connection->insert($this->table(), ['source_key' => $key] + $row);
        }
    }

    public function page(string $runId, string $lastKey): array
    {
        $connection = $this->connection();
        return $connection->fetchCol(
            $connection->select()->from($this->table(), 'source_key')->where('run_id = ?', $runId)
                ->where('source_key > ?', $lastKey)->order('source_key')->limit(200)
        );
    }

    public function previewTable(): string
    {
        $name = 'kramkit_migration_preview_' . bin2hex(random_bytes(8));
        $connection = $this->connection();
        $connection->createTemporaryTable(
            $connection->newTable($name)
                ->addColumn('source_key', Table::TYPE_TEXT, 64, ['primary' => true, 'nullable' => false], 'Source key')
                ->addColumn('payload_hash', Table::TYPE_TEXT, 64, ['nullable' => false], 'Payload digest')
                ->addColumn('conflict', Table::TYPE_SMALLINT, null, ['nullable' => false, 'default' => 0], 'Conflicting identity')
                ->addColumn('seen', Table::TYPE_SMALLINT, null, ['nullable' => false, 'default' => 0], 'Previewed row')
                ->setComment('Review Migration Identity Preflight')
        );
        return $name;
    }

    public function stage(string $table, string $key, string $payload): void
    {
        $connection = $this->connection();
        $seen = $connection->fetchOne(
            $connection->select()->from($table, 'payload_hash')->where('source_key = ?', $key)
        );
        if ($seen === false) {
            $connection->insert($table, ['source_key' => $key, 'payload_hash' => $payload]);
        } elseif ($seen !== $payload) {
            $connection->update($table, ['conflict' => 1], ['source_key = ?' => $key]);
        }
    }

    public function staged(string $table, string $key): array
    {
        $connection = $this->connection();
        return $connection->fetchRow(
            $connection->select()->from($table, ['conflict', 'seen'])->where('source_key = ?', $key)
        );
    }

    public function markSeen(string $table, string $key): void
    {
        $this->connection()->update($table, ['seen' => 1], ['source_key = ?' => $key]);
    }
}
