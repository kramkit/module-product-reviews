<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Knowledge;

use InvalidArgumentException;
use KramKit\ProductReviews\Model\Invalidate;
use KramKit\ProductReviews\Model\Text;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Throwable;

class Library
{
    public const ENTRY = 'kramkit_rv_knowledge_entry';
    public const SOURCE = 'kramkit_rv_knowledge_source';
    public const SCOPE = 'kramkit_rv_knowledge_scope';
    public const AUDIT = 'kramkit_rv_knowledge_audit';
    private const PUBLIC_LIMIT = 10;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Specifications $specifications,
        private readonly Text $text,
        private readonly Invalidate $invalidate
    ) {
    }

    public function saveSource(
        int $entryId,
        int $expected,
        int $actor,
        string $question,
        string $answer,
        string $provenance,
        array $attributes
    ): array {
        $this->actor($actor);
        $version = [
            'state' => 'active',
            'question' => $this->text->question($question),
            'answer' => $this->text->answer($answer),
            'provenance' => $this->note($provenance, 1000),
            'attributes' => $this->json($this->specifications->fields($attributes)),
            'actor_id' => $actor,
        ];
        $result = $this->transaction(function () use ($entryId, $expected, $version): array {
            $db = $this->db();
            if ($entryId === 0) {
                if ($expected !== 0) {
                    throw new InvalidArgumentException('A new source starts at expected revision zero.');
                }
                $db->insert($this->table(self::ENTRY), ['revision' => 1, 'state' => 'active']);
                $entryId = (int)$db->lastInsertId($this->table(self::ENTRY));
                $revision = 1;
            } else {
                $source = $this->source($entryId, true);
                $this->expect((int)$source['revision'], $expected, 'source');
                $revision = $expected + 1;
                $db->update($this->table(self::ENTRY), ['revision' => $revision, 'state' => 'active'], ['entry_id = ?' => $entryId]);
            }
            $db->insert($this->table(self::SOURCE), ['entry_id' => $entryId, 'revision' => $revision] + $version);
            return ['entry_id' => $entryId, 'revision' => $revision, 'state' => 'active'];
        });
        if ($entryId !== 0) {
            $this->invalidate->pages();
        }
        return $result;
    }

    public function preview(int $entryId, array $skus, string $storeCode): array
    {
        if ($skus === [] || count($skus) > 50) {
            throw new InvalidArgumentException('Provide one to fifty exact SKUs to preview.');
        }
        $source = $this->source($entryId, false);
        $store = $this->specifications->store($storeCode);
        $codes = $this->attributes($source);
        $products = [];
        foreach (array_unique($skus) as $sku) {
            try {
                $product = $this->specifications->product($sku, $store);
                $snapshot = $this->specifications->snapshot($product, $store, $codes);
                $scope = $this->scope($entryId, $snapshot['product_id'], $snapshot['store_id'], false);
                $digest = Specifications::digest($snapshot);
                $products[] = [
                    'sku' => $sku,
                    'local_revision' => (int)($scope['revision'] ?? 0),
                    'status' => $this->scopeStatus($source, $scope, $digest),
                    'spec_digest' => $digest,
                    'specifications' => $snapshot,
                ];
            } catch (InvalidArgumentException | NoSuchEntityException $exception) {
                $products[] = ['sku' => $sku, 'status' => 'unavailable', 'reason' => $exception->getMessage()];
            }
        }
        return [
            'entry_id' => $entryId, 'source_revision' => (int)$source['revision'], 'source_state' => $source['state'],
            'question' => $source['question'], 'answer' => $source['answer'], 'provenance' => $source['provenance'],
            'affected' => $products,
        ];
    }

    public function publish(
        int $entryId,
        int $sourceRevision,
        int $expected,
        int $actor,
        string $sku,
        string $storeCode,
        string $digest,
        string $kind,
        string $question,
        string $answer,
        string $note
    ): array {
        $this->actor($actor);
        $note = $this->note($note, 255);
        $store = $this->specifications->store($storeCode);
        $storeId = (int)$store->getId();
        $product = $this->specifications->product($sku, $store);
        $productId = (int)$product->getId();
        $result = $this->transaction(function () use (
            $entryId,
            $sourceRevision,
            $expected,
            $actor,
            $digest,
            $kind,
            $question,
            $answer,
            $note,
            $store,
            $product,
            $productId,
            $storeId
        ): array {
            $source = $this->source($entryId, true);
            $this->expect((int)$source['revision'], $sourceRevision, 'source');
            if ($source['state'] !== 'active') {
                throw new InvalidArgumentException('The source entry is withdrawn.');
            }
            $scope = $this->scope($entryId, $productId, $storeId, true);
            $this->expect((int)($scope['revision'] ?? 0), $expected, 'local');
            $snapshot = $this->specifications->snapshot($product, $store, $this->attributes($source));
            $current = Specifications::digest($snapshot);
            if ($current !== $digest) {
                throw new InvalidArgumentException('Product specifications changed. Review a new preview before approving.');
            }
            $locale = $snapshot['locale'];
            [$question, $answer] = $this->edition($kind, $locale, $source, $question, $answer);
            $keys = ['entry_id' => $entryId, 'product_id' => $productId, 'store_id' => $storeId];
            $row = [
                'revision' => $expected + 1, 'source_revision' => $sourceRevision, 'state' => 'published',
                'locale' => $locale, 'kind' => $kind, 'question' => $question, 'answer' => $answer,
                'spec_digest' => $current, 'updated_at' => gmdate('Y-m-d H:i:s'),
            ];
            $this->writeScope($keys, $row, $scope !== false);
            $this->audit($keys, $row, $actor, 'published', $note, $snapshot);
            return $keys + ['revision' => $row['revision'], 'status' => 'published'];
        });
        $this->invalidate->pages($productId, $storeId);
        return $result;
    }

    public function withdraw(
        int $entryId,
        int $expected,
        int $actor,
        string $note,
        ?int $productId = null,
        ?int $storeId = null
    ): array {
        $this->actor($actor);
        $note = $this->note($note, 255);
        if (($productId === null) !== ($storeId === null)) {
            throw new InvalidArgumentException('Use both the product and store IDs for a local withdrawal.');
        }
        $result = $this->transaction(function () use ($entryId, $expected, $actor, $note, $productId, $storeId): array {
            $source = $this->source($entryId, true);
            if ($productId === null) {
                $this->expect((int)$source['revision'], $expected, 'source');
                $revision = $expected + 1;
                $this->db()->update(
                    $this->table(self::ENTRY),
                    ['revision' => $revision, 'state' => 'withdrawn'],
                    ['entry_id = ?' => $entryId]
                );
                unset($source['created_at']);
                $source['state'] = 'withdrawn';
                $source['revision'] = $revision;
                $source['actor_id'] = $actor;
                $source['provenance'] = $note;
                $this->db()->insert($this->table(self::SOURCE), $source);
                return ['entry_id' => $entryId, 'revision' => $revision, 'status' => 'withdrawn'];
            }
            $scope = $this->scope($entryId, $productId, $storeId, true);
            if ($scope === false) {
                throw new InvalidArgumentException('The local edition does not exist.');
            }
            $this->expect((int)$scope['revision'], $expected, 'local');
            $keys = ['entry_id' => $entryId, 'product_id' => $productId, 'store_id' => $storeId];
            $row = array_diff_key($scope, $keys);
            $row['revision'] = $expected + 1;
            $row['state'] = 'withdrawn';
            $row['updated_at'] = gmdate('Y-m-d H:i:s');
            $this->writeScope($keys, $row, true);
            $this->audit($keys, $row, $actor, 'withdrawn', $note, null);
            return $keys + ['revision' => $row['revision'], 'status' => 'withdrawn'];
        });
        $this->invalidate->pages($productId ?? 0, $storeId ?? 0);
        return $result;
    }

    public function history(int $entryId, int $after = 0, ?int $productId = null, ?int $storeId = null): array
    {
        $this->source($entryId, false);
        if (($productId === null) !== ($storeId === null)) {
            throw new InvalidArgumentException('Use both the product and store IDs for local edition history.');
        }
        $db = $this->db();
        $audit = $db->select()->from($this->table(self::AUDIT))->where('entry_id = ?', $entryId)
            ->where('revision > ?', $after)->order(['revision', 'product_id', 'store_id'])->limit(101);
        if ($productId !== null) {
            $audit->where('product_id = ?', $productId)->where('store_id = ?', $storeId);
        }
        $decisions = $db->fetchAll($audit);
        return [
            'sources' => $db->fetchAll($db->select()->from($this->table(self::SOURCE))
                ->where('entry_id = ?', $entryId)->where('revision > ?', $after)->order('revision')->limit(100)),
            'editions' => array_slice($decisions, 0, 100),
            'editions_truncated' => count($decisions) > 100,
            'scopes' => $db->fetchAll($db->select()->from($this->table(self::SCOPE), [
                'product_id', 'store_id', 'revision', 'source_revision', 'state', 'locale', 'updated_at',
            ])->where('entry_id = ?', $entryId)->order(['product_id', 'store_id'])->limit(100)),
        ];
    }

    public function published(int $productId, int $storeId, string $term): array
    {
        if ($productId < 1 || $storeId < 1) {
            return [];
        }
        $term = $this->text->search($term);
        $db = $this->db();
        $query = $db->select()
            ->from(['k' => $this->table(self::SCOPE)], ['entry_id', 'question', 'answer', 'revision', 'updated_at', 'spec_digest'])
            ->join(['e' => $this->table(self::ENTRY)], 'e.entry_id = k.entry_id AND e.revision = k.source_revision', [])
            ->join(['v' => $this->table(self::SOURCE)], 'v.entry_id = e.entry_id AND v.revision = e.revision', ['attributes'])
            ->where('k.product_id = ?', $productId)->where('k.store_id = ?', $storeId)
            ->where('k.state = ?', 'published')->where('e.state = ?', 'active')
            ->order('k.entry_id')->limit(30);
        if ($term !== '') {
            $query->where("k.question LIKE ? ESCAPE '!' OR k.answer LIKE ? ESCAPE '!'", $this->text->contains($term));
        }
        $out = [];
        $last = 0;
        $product = null;
        do {
            $page = clone $query;
            $rows = $db->fetchAll($page->where('k.entry_id > ?', $last));
            if ($rows !== [] && $product === null) {
                try {
                    $store = $this->specifications->store($storeId);
                    $product = $this->specifications->product($productId, $store);
                } catch (NoSuchEntityException) {
                    return [];
                }
            }
            foreach ($rows as $row) {
                $last = (int)$row['entry_id'];
                try {
                    $snapshot = $this->specifications->snapshot($product, $store, $this->attributes($row));
                } catch (InvalidArgumentException) {
                    continue;
                }
                if (Specifications::digest($snapshot) === $row['spec_digest']) {
                    $out[] = [
                        'entry_id' => $last, 'question' => $row['question'], 'answer' => $row['answer'],
                        'revision' => (int)$row['revision'], 'updated_at' => $row['updated_at'],
                    ];
                    if (count($out) === self::PUBLIC_LIMIT) {
                        return $out;
                    }
                }
            }
        } while (count($rows) === 30);
        return $out;
    }

    private function source(int $id, bool $lock): array
    {
        $db = $this->db();
        $source = $db->fetchRow($db->select()->from(['e' => $this->table(self::ENTRY)], [])
            ->join(['s' => $this->table(self::SOURCE)], 's.entry_id = e.entry_id AND s.revision = e.revision')
            ->where('e.entry_id = ?', $id)->forUpdate($lock));
        if (!$source) {
            throw new InvalidArgumentException('The knowledge source entry was not found.');
        }
        return $source;
    }

    private function scope(int $entryId, int $productId, int $storeId, bool $lock): array|false
    {
        $db = $this->db();
        return $db->fetchRow($db->select()->from($this->table(self::SCOPE))
            ->where('entry_id = ?', $entryId)->where('product_id = ?', $productId)->where('store_id = ?', $storeId)
            ->forUpdate($lock));
    }

    private function scopeStatus(array $source, array|false $scope, string $digest): string
    {
        return match (true) {
            $source['state'] === 'withdrawn' => 'source_withdrawn',
            $scope === false => 'unpublished',
            $scope['state'] === 'withdrawn' => 'withdrawn',
            (int)$scope['source_revision'] !== (int)$source['revision'] => 'source_changed',
            $scope['spec_digest'] !== $digest => 'specifications_changed',
            default => 'published',
        };
    }

    private function edition(string $kind, string $locale, array $source, string $question, string $answer): array
    {
        if ($kind === 'original' && ($locale === 'en' || str_starts_with($locale, 'en-'))
            && $question === '' && $answer === '') {
            return [$source['question'], $source['answer']];
        }
        if (in_array($kind, ['translation', 'override'], true)) {
            return [$this->text->question($question), $this->text->answer($answer)];
        }
        throw new InvalidArgumentException('Use the original source for an English store or supply an explicit local translation or override.');
    }

    private function writeScope(array $keys, array $row, bool $exists): void
    {
        $db = $this->db();
        if ($exists) {
            $db->update($this->table(self::SCOPE), $row, [
                'entry_id = ?' => $keys['entry_id'], 'product_id = ?' => $keys['product_id'], 'store_id = ?' => $keys['store_id'],
            ]);
        } else {
            $db->insert($this->table(self::SCOPE), $keys + $row);
        }
    }

    private function audit(array $keys, array $row, int $actor, string $action, string $note, ?array $specifications): void
    {
        $this->db()->insert($this->table(self::AUDIT), $keys + [
            'revision' => $row['revision'], 'actor_id' => $actor, 'action' => $action, 'note' => $note,
            'snapshot' => $this->json(['edition' => $row, 'specifications' => $specifications]),
        ]);
    }

    private function attributes(array $row): array
    {
        return json_decode($row['attributes'], true, 8, JSON_THROW_ON_ERROR);
    }

    private function actor(int $id): void
    {
        $db = $this->db();
        $actor = $db->fetchOne($db->select()->from($this->table('admin_user'), 'user_id')
            ->where('user_id = ?', $id)->where('is_active = 1'));
        if (!$actor) {
            throw new InvalidArgumentException('Provide the active Magento admin ID approving this decision.');
        }
    }

    private function expect(int $actual, int $expected, string $kind): void
    {
        if ($actual !== $expected) {
            throw new InvalidArgumentException("The {$kind} revision changed. Preview the current version and review it again.");
        }
    }

    private function note(string $input, int $limit): string
    {
        $value = $this->text->answer($input);
        if (mb_strlen($value) > $limit) {
            throw new InvalidArgumentException("Provide a decision note of up to {$limit} characters.");
        }
        return $value;
    }

    private function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function transaction(callable $operation): array
    {
        $db = $this->db();
        $db->beginTransaction();
        try {
            $result = $operation();
            $db->commit();
            return $result;
        } catch (Throwable $exception) {
            $db->rollBack();
            throw $exception;
        }
    }

    private function db(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    private function table(string $table): string
    {
        return $this->resource->getTableName($table);
    }
}
