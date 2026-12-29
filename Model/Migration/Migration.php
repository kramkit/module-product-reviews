<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Migration;

use InvalidArgumentException;
use JsonException;
use Magento\Framework\Lock\LockManagerInterface;
use RuntimeException;
use Throwable;

class Migration
{
    private const LOCK = 'kramkit_product_review_migration';

    public function __construct(
        private readonly Normalize $normalize,
        private readonly FieldMap $maps,
        private readonly RecordStream $records,
        private readonly PrivateFiles $files,
        private readonly Catalog $catalog,
        private readonly Ledger $ledger,
        private readonly NativeReview $native,
        private readonly LockManagerInterface $locks
    ) {
    }

    public function import(
        string $file,
        string $format,
        ?string $mapFile,
        ?string $ratingCode,
        bool $apply,
        bool $publishApproved,
        string $runId,
        $report
    ): array {
        $mapping = $this->maps->load($mapFile);
        return $this->locked(function () use (
            $file,
            $format,
            $mapping,
            $ratingCode,
            $apply,
            $publishApproved,
            $runId,
            $report
        ): array {
            $counts = ['imported' => 0, 'would_import' => 0, 'duplicate' => 0, 'conflict' => 0, 'rejected' => 0];
            $preview = $this->ledger->previewTable();
            $spool = tmpfile();
            try {
                if ($spool === false) {
                    throw new RuntimeException('A private migration preflight file could not be created.');
                }
                $this->stage($file, $format, $mapping, $ratingCode, $publishApproved, $preview, $spool, $report, $counts);
                if (!rewind($spool)) {
                    throw new RuntimeException('The migration preflight file could not be read.');
                }
                while (($line = fgets($spool)) !== false) {
                    $row = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
                    $review = $row['review'];
                    try {
                        $staged = $this->ledger->staged($preview, $row['key']);
                        if ((int)$staged['conflict'] === 1) {
                            $result = ['status' => 'conflict', 'reason' => 'The source identity has different valid payloads in the same file.'];
                        } elseif ($apply) {
                            $result = $this->transaction(
                                fn(): array => $this->importRow($review, $ratingCode, $publishApproved, $runId, $row['payload'])
                            );
                        } else {
                            $result = $this->planRow($row['key'], $row['payload'], (int)$staged['seen'] === 1);
                            $this->ledger->markSeen($preview, $row['key']);
                        }
                    } catch (InvalidArgumentException | JsonException $exception) {
                        $result = ['status' => 'rejected', 'reason' => $exception->getMessage()];
                    }
                    $this->record($report, $counts, $row['line'], $row['original'], $review, $result);
                    if ($result['status'] === 'imported') {
                        $this->native->refresh($result['product_id']);
                    }
                }
                if (!feof($spool)) {
                    throw new RuntimeException('The migration preflight file could not be fully read.');
                }
            } finally {
                if (is_resource($spool)) {
                    fclose($spool);
                }
                $this->ledger->connection()->dropTemporaryTable($preview);
            }
            return $counts;
        });
    }

    public function rollback(string $runId, bool $apply, $report): array
    {
        return $this->locked(function () use ($runId, $apply, $report): array {
            $counts = ['removed' => 0, 'would_remove' => 0, 'skipped' => 0, 'refused' => 0];
            $lastKey = '';
            while ($keys = $this->ledger->page($runId, $lastKey)) {
                foreach ($keys as $key) {
                    $result = $this->transaction(fn(): array => $this->rollbackRow($key, $runId, $apply));
                    if ($result['status'] === 'removed') {
                        $this->native->refresh($result['product_id']);
                    }
                    $counts[$result['status']]++;
                    $this->files->line($report, ['source_key' => $key] + $result);
                    $lastKey = $key;
                }
            }
            return $counts;
        });
    }

    public function erase(string $source, string $id): array
    {
        $key = $this->normalize->key($this->normalize->source($source), $this->normalize->identifier($id));
        return $this->locked(function () use ($key): array {
            $result = $this->transaction(function () use ($key): array {
                $row = $this->ledger->find($key, true);
                if ($row === false) {
                    return ['status' => 'missing'];
                }
                if ($row['state'] === 'erased') {
                    return ['status' => 'already_erased'];
                }
                $productId = null;
                if ($row['review_id'] !== null) {
                    $id = (string)$row['review_id'];
                    $snapshot = $this->native->snapshot($id, true);
                    if ($this->native->dependent($id)) {
                        return ['status' => 'refused', 'reason' => 'Dependent records require a separate privacy review.'];
                    }
                    if ($snapshot['review'] !== []) {
                        $productId = $this->native->delete($id, $snapshot);
                    }
                }
                $this->clear($key, 'erased');
                return ['status' => 'erased', 'product_id' => $productId];
            });
            if (isset($result['product_id'])) {
                $this->native->refresh($result['product_id']);
            }
            return $result;
        });
    }

    private function stage(
        string $file,
        string $format,
        array $mapping,
        ?string $ratingCode,
        bool $publishApproved,
        string $preview,
        $spool,
        $report,
        array &$counts
    ): void {
        foreach ($this->records->read($file, $format) as $line => $record) {
            $review = null;
            try {
                if ($record['error'] !== null) {
                    throw new InvalidArgumentException($record['error']);
                }
                $review = $this->normalize->review($this->maps->apply($record['row'], $mapping));
                [, , $key, $payload] = $this->prepare($review, $ratingCode, $publishApproved);
                $this->ledger->stage($preview, $key, $payload);
                $this->files->line($spool, [
                    'line' => $line, 'review' => $review, 'original' => $record['row'], 'key' => $key, 'payload' => $payload,
                ]);
            } catch (InvalidArgumentException | JsonException $exception) {
                $this->record($report, $counts, $line, $record['row'], $review, [
                    'status' => 'rejected', 'reason' => $exception->getMessage(),
                ]);
            }
        }
    }

    private function record($report, array &$counts, int $line, array|string $original, ?array $review, array $result): void
    {
        $status = $result['status'];
        $counts[$status]++;
        $entry = ['line' => $line] + $result;
        if ($review !== null) {
            $entry['source'] = $review['source'];
            $entry['source_id'] = $review['source_id'];
        }
        if (in_array($status, ['conflict', 'rejected'], true)) {
            $entry['original'] = $original;
        }
        $this->files->line($report, $entry);
    }

    private function planRow(string $key, string $payload, bool $seen): array
    {
        return $this->existing($this->ledger->find($key, false), $payload)
            ?? ['status' => $seen ? 'duplicate' : 'would_import'];
    }

    private function importRow(
        array $review,
        ?string $ratingCode,
        bool $publishApproved,
        string $runId,
        string $expectedPayload
    ): array {
        [$review, $target, $key, $payload] = $this->prepare($review, $ratingCode, $publishApproved);
        if ($payload !== $expectedPayload) {
            return ['status' => 'conflict', 'reason' => 'The destination mapping changed during the import.'];
        }
        $existing = $this->ledger->find($key, true);
        $decision = $this->existing($existing, $payload);
        if ($decision !== null) {
            return $decision;
        }

        $id = $this->native->insert($review, $target);
        $snapshot = $this->native->snapshot($id, false);
        $metadata = array_diff_key($review, array_flip(['title', 'detail', 'nickname']));
        $metadata['provenance'] = 'unverified_import';
        $metadata['applied_status'] = $review['status'];
        $metadata['status'] = $review['source_status'];
        unset($metadata['source_status']);
        $this->ledger->save($key, [
            'review_id' => $id,
            'run_id' => $runId,
            'state' => 'active',
            'payload_hash' => $payload,
            'snapshot_hash' => $this->native->hash($snapshot),
            'metadata' => $this->files->json($metadata),
        ], $existing !== false);
        return ['status' => 'imported', 'review_id' => $id, 'product_id' => $target['product_id']];
    }

    private function prepare(array $review, ?string $ratingCode, bool $publishApproved): array
    {
        $target = $this->catalog->resolve($review, $ratingCode);
        $key = $this->normalize->key($review['source'], $review['source_id']);
        $review['source_status'] = $review['status'];
        if (!$publishApproved && $review['status'] === 'approved') {
            $review['status'] = 'pending';
        }
        $payload = hash('sha256', $this->files->json([$review, $target]));
        return [$review, $target, $key, $payload];
    }

    private function existing(array|false $row, string $payload): ?array
    {
        if ($row === false || $row['state'] === 'rolled_back') {
            return null;
        }
        if ($row['state'] === 'active' && $row['review_id'] !== null && $row['payload_hash'] === $payload) {
            return ['status' => 'duplicate', 'review_id' => (string)$row['review_id']];
        }
        return [
            'status' => 'conflict',
            'reason' => match (true) {
                $row['state'] === 'erased' => 'The source identity was erased and is blocked from replay.',
                $row['review_id'] === null => 'The original Magento review was removed outside import rollback.',
                default => 'The original source identity already belongs to a different import payload.',
            },
        ];
    }

    private function rollbackRow(string $key, string $runId, bool $apply): array
    {
        $row = $this->ledger->find($key, true);
        if ($row === false || $row['run_id'] !== $runId || $row['state'] === 'rolled_back') {
            return ['status' => 'skipped'];
        }
        if ($row['state'] !== 'active' || $row['review_id'] === null) {
            return ['status' => 'refused', 'reason' => 'The native review is no longer owned by this import.'];
        }
        $id = (string)$row['review_id'];
        $snapshot = $this->native->snapshot($id, true);
        if ($snapshot['review'] === [] || $this->native->hash($snapshot) !== $row['snapshot_hash']) {
            return ['status' => 'refused', 'review_id' => $id, 'reason' => 'The native review, stores or votes changed.'];
        }
        if ($this->native->dependent($id)) {
            return ['status' => 'refused', 'review_id' => $id, 'reason' => 'The review has dependent records.'];
        }
        if (!$apply) {
            return ['status' => 'would_remove', 'review_id' => $id];
        }
        $product = $this->native->delete($id, $snapshot);
        $this->clear($key, 'rolled_back');
        return ['status' => 'removed', 'review_id' => $id, 'product_id' => $product];
    }

    private function clear(string $key, string $state): void
    {
        $this->ledger->save($key, [
            'review_id' => null, 'payload_hash' => null, 'snapshot_hash' => null, 'metadata' => null, 'state' => $state,
        ], true);
    }

    private function locked(callable $operation): array
    {
        if (!$this->locks->lock(self::LOCK, 0)) {
            throw new RuntimeException('A review migration is already running.');
        }
        try {
            return $operation();
        } finally {
            $this->locks->unlock(self::LOCK);
        }
    }

    private function transaction(callable $operation): array
    {
        $connection = $this->ledger->connection();
        $connection->beginTransaction();
        try {
            $result = $operation();
            $connection->commit();
            return $result;
        } catch (Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }
    }
}
