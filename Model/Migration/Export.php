<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Migration;

use Generator;
use InvalidArgumentException;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Store\Api\Data\StoreInterface;
use RuntimeException;

class Export
{
    private const COLUMNS = [
        'source', 'source_id', 'store', 'sku', 'variant_sku', 'language', 'status',
        'created_at', 'nickname', 'title', 'detail', 'rating', 'rating_min', 'rating_max',
        'media_rights', 'media_urls', 'native_votes', 'native_review_id', 'native_status',
        'observed_native_votes', 'provenance',
    ];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Catalog $catalog,
        private readonly Normalize $normalize,
        private readonly NativeReview $native,
        private readonly PrivateFiles $files
    ) {
    }

    public function write(
        string $storeCode,
        string $namespace,
        string $format,
        ?string $reviewId,
        ?string $customerId,
        $output
    ): array {
        if (!in_array($format, ['csv', 'jsonl'], true)) {
            throw new InvalidArgumentException('Choose csv or jsonl export.');
        }
        $namespace = $this->normalize->source($namespace);
        $store = $this->catalog->store($storeCode);
        $count = 0;
        if ($format === 'csv') {
            $this->csv($output, self::COLUMNS);
        }
        foreach ($this->rows($store, $namespace, $reviewId, $customerId) as $row) {
            unset($row['product_id'], $row['public_votes']);
            if ($format === 'jsonl') {
                $this->files->line($output, $row);
            } else {
                $this->csv($output, array_map(fn(string $key): mixed => $row[$key], self::COLUMNS));
            }
            $count++;
        }
        return ['exported' => $count];
    }

    public function rows(
        StoreInterface $store,
        string $namespace,
        ?string $reviewId = null,
        ?string $customerId = null,
        bool $approvedOnly = false
    ): Generator {
        $connection = $this->resource->getConnection();
        $storeId = (int)$store->getId();
        $locale = $this->catalog->locale($store);
        $entityId = $this->native->entityId();
        $last = '0';
        $idSelect = $connection->select()->from(['r' => $this->table('review')], ['review_id'])
            ->join(['s' => $this->table('review_store')], 's.review_id = r.review_id', [])
            ->join(['d' => $this->table('review_detail')], 'd.review_id = r.review_id', [])
            ->where('r.entity_id = ?', $entityId)->where('s.store_id = ?', $storeId)
            ->columns(['detail_id' => new Expression('MIN(d.detail_id)')])
            ->group('r.review_id')->order('r.review_id')->limit(200);
        if ($reviewId !== null) {
            $idSelect->where('r.review_id = ?', $reviewId);
        }
        if ($customerId !== null) {
            $idSelect->where('d.customer_id = ?', $customerId);
        }
        if ($approvedOnly) {
            $idSelect->where('r.status_id = ?', Normalize::STATUSES['approved']);
        }

        do {
            $ids = clone $idSelect;
            $ids->where('r.review_id > ?', $last);
            $rows = $connection->fetchAll($connection->select()
                ->from(['i' => $ids], [])
                ->join(['r' => $this->table('review')], 'r.review_id = i.review_id', [
                    'review_id', 'entity_pk_value', 'created_at', 'status_id',
                ])->join(['d' => $this->table('review_detail')], 'd.detail_id = i.detail_id', [
                    'nickname', 'title', 'detail',
                ])->joinLeft(
                    ['p' => $this->table('catalog_product_entity')],
                    'p.entity_id = r.entity_pk_value',
                    ['sku']
                )->joinLeft(['m' => $this->table(Ledger::TABLE)], 'm.review_id = r.review_id', ['metadata'])
                ->order('r.review_id'));
            $votes = $this->votes(array_column($rows, 'review_id'), $storeId);
            foreach ($rows as $row) {
                $id = (string)$row['review_id'];
                $last = $id;
                yield $this->record($row, $votes[$id] ?? [], $store->getCode(), $locale, $namespace);
            }
        } while (count($rows) === 200);
    }

    public function spreadsheetCell(string $value): string
    {
        return preg_match('/\A(?:[\p{Z}\p{C}\s]*[=+\-@]|[\t\r\n])/u', $value) === 1 ? "'" . $value : $value;
    }

    private function record(array $row, array $votes, string $store, string $locale, string $namespace): array
    {
        $metadata = $row['metadata'] === null ? [] : json_decode($row['metadata'], true, 16, JSON_THROW_ON_ERROR);
        $status = array_search((int)$row['status_id'], Normalize::STATUSES, true);
        $nativeVotes = [];
        $storeValues = [];
        foreach ($votes as $vote) {
            $nativeVotes[] = ['code' => $vote['rating_code'], 'value' => (int)$vote['value']];
            if ((int)$vote['eligible'] === 1 && (int)$vote['entity_pk_value'] === (int)$row['entity_pk_value']) {
                $storeValues[] = ['code' => $vote['rating_code'], 'value' => (int)$vote['value']];
            }
        }
        return [
            'source' => $metadata['source'] ?? $namespace,
            'source_id' => $metadata['source_id'] ?? (string)$row['review_id'],
            'store' => $store,
            'sku' => $row['sku'],
            'variant_sku' => $metadata['variant_sku'] ?? null,
            'language' => $metadata['language'] ?? $locale,
            'status' => ($metadata['applied_status'] ?? null) === $status ? $metadata['status'] : $status,
            'created_at' => $metadata['created_at'] ?? str_replace(' ', 'T', $row['created_at']) . 'Z',
            'nickname' => $row['nickname'], 'title' => $row['title'], 'detail' => $row['detail'],
            'rating' => $metadata['rating'] ?? null, 'rating_min' => $metadata['rating_min'] ?? null,
            'rating_max' => $metadata['rating_max'] ?? null,
            'media_rights' => $metadata['media_rights'] ?? 'unknown',
            'media_urls' => $metadata['media_urls'] ?? [],
            'native_votes' => $metadata['native_votes'] ?? $nativeVotes,
            'native_review_id' => (string)$row['review_id'], 'native_status' => $status,
            'observed_native_votes' => $nativeVotes,
            'provenance' => $metadata['provenance'] ?? 'magento_native',
            'product_id' => (int)$row['entity_pk_value'],
            'public_votes' => $storeValues,
        ];
    }

    private function votes(array $ids, int $storeId): array
    {
        if ($ids === []) {
            return [];
        }
        $connection = $this->resource->getConnection();
        $join = 's.rating_id = r.rating_id AND ' . $connection->quoteInto('s.store_id = ?', $storeId);
        $select = $connection->select()
            ->from(['v' => $this->table('rating_option_vote')], ['review_id', 'entity_pk_value', 'value'])
            ->join(['r' => $this->table('rating')], 'r.rating_id = v.rating_id', ['rating_code'])
            ->join(['e' => $this->table('rating_entity')], 'e.entity_id = r.entity_id', [])
            ->joinLeft(['s' => $this->table('rating_store')], $join, [])
            ->columns(['eligible' => new Expression('s.store_id IS NOT NULL AND r.is_active = 1')])
            ->where('e.entity_code = ?', 'product')->where('v.review_id IN (?)', $ids)
            ->where('v.value BETWEEN 1 AND 5')->order(['r.rating_code', 'v.vote_id']);
        $result = [];
        foreach ($connection->fetchAll($select) as $vote) {
            $result[$vote['review_id']][] = $vote;
        }
        return $result;
    }

    private function csv($output, array $row): void
    {
        $cells = [];
        foreach ($row as $value) {
            $cells[] = $this->spreadsheetCell(is_array($value) ? $this->files->json($value) : (string)$value);
        }
        if (fputcsv($output, $cells, ',', '"', '', "\r\n") === false) {
            throw new RuntimeException('The CSV output could not be fully written.');
        }
    }

    private function table(string $table): string
    {
        return $this->resource->getTableName($table);
    }
}
