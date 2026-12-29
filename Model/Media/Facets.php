<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Media;

use KramKit\ProductReviews\Model\Text;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;

class Facets
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Scope $scope,
        private readonly Text $text
    ) {
    }

    public function apply(Select $query, int $storeId, array $filters): void
    {
        [$media, $prompt] = $this->filters($filters);
        if ($media === '' && $prompt === '') {
            return;
        }
        if (!$this->scope->enabled($storeId)) {
            $query->where('1 = 0');
            return;
        }
        if ($media !== '') {
            $query->where($this->hasMedia($storeId, $media, 'r.review_id'));
        }
        if ($prompt !== '') {
            $query->where($this->hasPrompt($storeId, $prompt, 'r.review_id'));
        }
    }

    /**
     * Count each matching review once for each available facet. Keep the opposite facet selected.
     */
    public function counts(array $products, int $storeId, string $term, array $filters = []): array
    {
        $result = ['media' => ['1' => 0, 'photo' => 0, 'video' => 0], 'prompt' => array_fill_keys(Prompts::KEYS, 0)];
        if (!$products || !$this->scope->enabled($storeId)) {
            return $result;
        }

        // Start at the small set of published contributions on these products. A review with two
        // photos and a video contributes once to each kind and once to the combined media count.
        [$media, $prompt] = $this->filters($filters);
        $db = $this->resource->getConnection();
        $files = $this->matchingItems(Scope::MEDIA, $products, $storeId, $term);
        $answers = $this->matchingItems(Scope::PROMPTS, $products, $storeId, $term);
        if ($prompt !== '') {
            $matching = $this->scope->publicItems(Scope::PROMPTS, ['review_id'], $storeId)
                ->where('item.product_id IN (?)', $products)->where('item.prompt = ?', $prompt);
            $files->where('item.review_id IN (?)', $matching);
        }
        if ($media !== '') {
            $matching = $this->scope->publicItems(Scope::MEDIA, ['review_id'], $storeId)
                ->where('item.product_id IN (?)', $products);
            if ($media !== '1') {
                $matching->where('item.kind = ?', $media);
            }
            $answers->where('item.review_id IN (?)', $matching);
        }
        $counts = $db->fetchRow($files->columns([
            'total' => new Expression('COUNT(DISTINCT item.review_id)'),
            'photo' => new Expression("COUNT(DISTINCT CASE WHEN item.kind = 'photo' THEN item.review_id END)"),
            'video' => new Expression("COUNT(DISTINCT CASE WHEN item.kind = 'video' THEN item.review_id END)")
        ]));
        $result['media'] = [1 => (int)$counts['total'], 'photo' => (int)$counts['photo'], 'video' => (int)$counts['video']];
        $prompts = $db->fetchPairs($answers->columns([
            'item.prompt', 'amount' => new Expression('COUNT(DISTINCT item.review_id)')
        ])->group('item.prompt'));
        foreach (Prompts::KEYS as $key) {
            $result['prompt'][$key] = (int)($prompts[$key] ?? 0);
        }
        return $result;
    }

    private function matchingItems(string $table, array $products, int $storeId, string $term): Select
    {
        $query = $this->scope->publicItems($table, [], $storeId)->where('item.product_id IN (?)', $products);
        if ($term !== '') {
            $detail = $this->resource->getConnection()->select()
                ->from($this->resource->getTableName('review_detail'), 'detail_id')
                ->where('review_id = item.review_id')
                ->where("title LIKE ? ESCAPE '!' OR detail LIKE ? ESCAPE '!'", $this->text->contains($term));
            $query->where('EXISTS ?', $detail);
        }
        return $query;
    }

    private function hasMedia(int $storeId, string $kind, string $reviewColumn): string
    {
        $query = $this->scope->publicItems(Scope::MEDIA, ['media_id'], $storeId)
            ->where('item.review_id = ' . $reviewColumn);
        if ($kind !== '1') {
            $query->where('item.kind = ?', $kind);
        }
        return 'EXISTS (' . $query . ')';
    }

    private function hasPrompt(int $storeId, string $prompt, string $reviewColumn): string
    {
        $query = $this->scope->publicItems(Scope::PROMPTS, ['prompt_id'], $storeId)
            ->where('item.review_id = ' . $reviewColumn)
            ->where('item.prompt = ?', $prompt);
        return 'EXISTS (' . $query . ')';
    }

    private function filters(array $filters): array
    {
        $media = $filters['media'] ?? '';
        $prompt = $filters['prompt'] ?? '';
        if ($media === true || $media === 1) {
            $media = '1';
        }
        return [
            in_array($media, ['1', 'photo', 'video'], true) ? $media : '',
            in_array($prompt, Prompts::KEYS, true) ? $prompt : ''
        ];
    }
}
