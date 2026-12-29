<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Collection;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\DuplicateException;

class Queue
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public static function utc(int $timestamp): string
    {
        return gmdate('Y-m-d H:i:s', $timestamp);
    }

    public static function timestamp(string $utc): int
    {
        return (int)strtotime($utc . ' UTC');
    }

    /** @param array<string, mixed> $job */
    public function add(array $job, int $now, int $due): bool
    {
        $db = $this->resource->getConnection();
        $db->beginTransaction();
        try {
            $db->insert($this->table(), $job + [
                'status' => 'queued',
                'due_at' => self::utc($due),
                'created_at' => self::utc($now),
                'updated_at' => self::utc($now),
            ]);
            $this->event((int)$db->lastInsertId($this->table()), 'queued', $now);
            $db->commit();
            return true;
        } catch (DuplicateException) {
            $db->commit();
            return false;
        } catch (\Throwable $exception) {
            $db->rollBack();
            throw $exception;
        }
    }

    /** @return array<string, mixed>|null */
    public function source(string $kind, int $sourceId, string $campaign): ?array
    {
        $db = $this->resource->getConnection();
        return $db->fetchRow($db->select()->from($this->table())
            ->where('kind = ?', $kind)->where('source_id = ?', $sourceId)->where('campaign = ?', $campaign)) ?: null;
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $db = $this->resource->getConnection();
        return $db->fetchRow($db->select()->from($this->table())->where('job_id = ?', $id)) ?: null;
    }

    /** @return array<string, mixed>|null */
    public function token(string $token, bool $lock = false): ?array
    {
        $db = $this->resource->getConnection();
        return $db->fetchRow($db->select()->from($this->table())
            ->where('kind = ?', 'invitation')->where('token_hash = ?', hash('sha256', $token))->forUpdate($lock)) ?: null;
    }

    /** @return array<int, array<string, mixed>> */
    public function due(int $now): array
    {
        $db = $this->resource->getConnection();
        return $db->fetchAll($db->select()->from($this->table())
            ->where('status IN (?)', ['queued', 'retry'])->where('due_at <= ?', self::utc($now))
            ->order(['due_at ASC', 'job_id ASC'])->limit(30));
    }

    /** @return array<int, int|string> */
    public function stale(int $now): array
    {
        $db = $this->resource->getConnection();
        return $db->fetchCol($db->select()->from($this->table(), ['job_id'])
            ->where('status = ?', 'sending')->where('updated_at < ?', self::utc($now - 1800))->limit(30));
    }

    /**
     * Use a compare-and-set state transition so revocation and submission cannot overwrite a delivery decision.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $where
     */
    public function change(int $jobId, array $data, string $decision, int $now, array $where = []): bool
    {
        $db = $this->resource->getConnection();
        $db->beginTransaction();
        try {
            $changed = $db->update($this->table(), $data + ['updated_at' => self::utc($now)], [
                'job_id = ?' => $jobId,
            ] + $where);
            if ($changed) {
                $this->event($jobId, $decision, $now);
            }
            $db->commit();
            return (bool)$changed;
        } catch (\Throwable $exception) {
            $db->rollBack();
            throw $exception;
        }
    }

    public function capRelease(string $recipient, int $cap, int $windowDays, int $now): ?int
    {
        if ($cap === 0) {
            return null;
        }
        $db = $this->resource->getConnection();
        $handoff = $db->fetchOne($db->select()->from($this->table(), ['handoff_at'])
            ->where('recipient = ?', $recipient)->where('kind = ?', 'invitation')
            ->where('handoff_at > ?', self::utc($now - $windowDays * 86400))
            ->order('handoff_at DESC')->limit(1, $cap - 1));
        return $handoff ? self::timestamp($handoff) + $windowDays * 86400 : null;
    }

    /** @return array<string, mixed> */
    public function history(int $jobId): array
    {
        $job = $this->find($jobId);
        if ($job === null) {
            return [];
        }
        unset($job['recipient'], $job['token_hash']);
        $db = $this->resource->getConnection();
        $job['events'] = $db->fetchAll($db->select()->from(
            $this->resource->getTableName('kramkit_review_mail_event'),
            ['decision', 'created_at']
        )->where('job_id = ?', $jobId)->order('event_id ASC'));
        return $job;
    }

    /** @return array<int, array<string, mixed>> */
    public function export(string $recipient): array
    {
        $db = $this->resource->getConnection();
        $ids = $db->fetchCol($db->select()->from($this->table(), ['job_id'])->where('recipient = ?', $recipient));
        return array_map(fn ($id) => $this->history((int)$id), $ids);
    }

    public function prune(int $storeId, int $cutoff, callable $removeSinkRecords): void
    {
        $db = $this->resource->getConnection();
        $db->beginTransaction();
        try {
            $ids = $db->fetchCol($db->select()->from($this->table(), ['job_id'])
                ->where('store_id = ?', $storeId)->where('updated_at < ?', self::utc($cutoff))
                ->where('expires_at IS NULL OR expires_at < ?', self::utc($cutoff))
                ->where('status NOT IN (?)', ['queued', 'retry', 'sending'])->limit(200)->forUpdate());
            if ($ids) {
                $removeSinkRecords(array_map('intval', $ids));
                $db->delete($this->table(), ['job_id IN (?)' => $ids]);
            }
            $db->commit();
        } catch (\Throwable $exception) {
            $db->rollBack();
            throw $exception;
        }
    }

    public function table(): string
    {
        return $this->resource->getTableName('kramkit_review_mail_job');
    }

    private function event(int $jobId, string $decision, int $now): void
    {
        $this->resource->getConnection()->insert($this->resource->getTableName('kramkit_review_mail_event'), [
            'job_id' => $jobId,
            'decision' => $decision,
            'created_at' => self::utc($now),
        ]);
    }
}
