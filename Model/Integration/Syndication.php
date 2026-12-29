<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Integration;

use Generator;
use InvalidArgumentException;

class Syndication
{
    private const FORMAT = 'kramkit-review-syndication-v1';

    public function __construct(
        private readonly Policy $policy,
        private readonly PublicContent $content,
        private readonly Files $files
    ) {
    }

    public function snapshot(string $storeCode, string $provider, string $output, ?string $previous): array
    {
        $store = $this->policy->store($storeCode);
        $this->policy->assertOptIn($store, 'syndication', $provider);
        $storeId = (int)$store->getId();
        $ids = $this->previousIds(null);
        if ($previous !== null) {
            [$previousStoreId, $ids] = $this->previous($previous, $storeCode, $provider);
            if ($previousStoreId !== $storeId) {
                throw new InvalidArgumentException('The previous exchange belongs to a different store view.');
            }
        }
        return $this->write($output, $storeCode, $storeId, $provider, $this->content->reviews($store), $ids);
    }

    public function withdraw(string $storeCode, string $provider, string $output, string $previous): array
    {
        Policy::provider($provider);
        [$storeId, $ids] = $this->previous($previous, $storeCode, $provider);
        return $this->write($output, $storeCode, $storeId, $provider, [], $ids);
    }

    private function write(
        string $output,
        string $storeCode,
        int $storeId,
        string $provider,
        iterable $reviews,
        Generator $ids
    ): array {
        return $this->files->write($output, function ($handle) use ($storeCode, $storeId, $provider, $reviews, $ids): array {
            $this->files->line($handle, [
                'record' => 'header', 'format' => self::FORMAT, 'store' => $storeCode, 'store_id' => $storeId,
                'provider' => $provider, 'generated_at' => gmdate('Y-m-d\TH:i:s\Z')
            ]);
            $exported = 0;
            $withdrawals = 0;
            foreach ($reviews as $row) {
                $id = $row['review_id'];
                while ($ids->valid() && $this->compare($ids->current(), $id) < 0) {
                    $this->files->line($handle, ['record' => 'withdrawal', 'review_id' => $ids->current()]);
                    $ids->next();
                    $withdrawals++;
                }
                if ($ids->valid() && $ids->current() === $id) {
                    $ids->next();
                }
                $this->files->line($handle, ['record' => 'review'] + $row);
                $exported++;
            }
            while ($ids->valid()) {
                $this->files->line($handle, ['record' => 'withdrawal', 'review_id' => $ids->current()]);
                $ids->next();
                $withdrawals++;
            }
            $counts = ['exported' => $exported, 'withdrawals' => $withdrawals];
            $this->files->line($handle, ['record' => 'complete'] + $counts);
            return $counts;
        });
    }

    private function previous(string $path, string $store, string $provider): array
    {
        $rows = $this->files->rows($path);
        $header = $rows->current();
        $storeId = $header['store_id'] ?? null;
        if (($header['record'] ?? null) !== 'header' || ($header['format'] ?? null) !== self::FORMAT
            || ($header['store'] ?? null) !== $store || ($header['provider'] ?? null) !== $provider
            || !is_int($storeId) || $storeId < 1
        ) {
            throw new InvalidArgumentException('The previous exchange must belong to this store view and provider.');
        }
        $rows->next();
        return [$storeId, $this->previousIds($rows)];
    }

    private function previousIds(?Generator $rows): Generator
    {
        if ($rows === null) {
            return;
        }
        $last = '0';
        $exported = 0;
        $withdrawals = 0;
        while ($rows->valid()) {
            $row = $rows->current();
            $rows->next();
            switch ($row['record'] ?? '') {
                case 'review':
                    $id = Policy::reviewId($row['review_id'] ?? null);
                    if ($this->compare($id, $last) <= 0) {
                        throw new InvalidArgumentException('The previous exchange has duplicate or unordered review IDs.');
                    }
                    $last = $id;
                    $exported++;
                    yield $id;
                    break;
                case 'withdrawal':
                    Policy::reviewId($row['review_id'] ?? null);
                    $withdrawals++;
                    break;
                case 'complete':
                    if ($rows->valid() || ($row['exported'] ?? null) !== $exported || ($row['withdrawals'] ?? null) !== $withdrawals) {
                        throw new InvalidArgumentException('The previous exchange does not reconcile with its completion record.');
                    }
                    return;
                default:
                    throw new InvalidArgumentException('The previous exchange contains an unsupported record.');
            }
        }
        throw new InvalidArgumentException('The previous exchange has no completion record.');
    }

    private function compare(string $left, string $right): int
    {
        return (strlen($left) <=> strlen($right)) ?: strcmp($left, $right);
    }
}
