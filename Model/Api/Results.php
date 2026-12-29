<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Api;

use KramKit\ProductReviews\Model\DiscussionService;

class Results
{
    public function __construct(private readonly DiscussionService $discussion)
    {
    }

    /**
     * Keep the public payload explicit so future internal fields remain private.
     */
    public function read(int $productId, array $filters): array
    {
        $results = $this->discussion->read($productId, $filters);
        $answerRows = [];
        foreach ($results['answers']['items'] as $item) {
            $answerRows[] = $this->fields($item, [
                'question_id', 'product_id', 'question', 'answer', 'source_id', 'source_revision', 'updated_at'
            ]) + [
                'community' => array_map(
                    fn (array $answer): array => $this->fields($answer, ['contribution_id', 'answer', 'disclosure']),
                    $item['community'] ?? []
                )
            ];
        }

        $reviewRows = [];
        foreach ($results['reviews']['items'] as $item) {
            $reviewRows[] = $this->fields($item, [
                'product_id', 'review_id', 'title', 'detail', 'nickname', 'created_at', 'stars', 'verified', 'disclosure',
                'variant', 'reply', 'featured', 'helpful', 'votes', 'imported'
            ]) + [
                'media' => array_map(
                    fn (array $media): array => $this->fields($media, [
                        'media_id', 'kind', 'caption', 'url', 'captions_url', 'transcript'
                    ]),
                    $item['media'] ?? []
                ),
                'prompts' => array_map(
                    fn (array $prompt): array => $this->fields($prompt, ['prompt', 'response', 'unit']),
                    $item['prompts'] ?? []
                )
            ];
        }

        $reviews = $results['reviews'];
        $facets = [];
        foreach (['media', 'prompt'] as $facet) {
            $facets[$facet] = [];
            foreach ($reviews['facets'][$facet] ?? [] as $value => $count) {
                $facets[$facet][] = ['value' => (string)$value, 'count' => (int)$count];
            }
        }
        $distribution = [];
        foreach ($reviews['distribution'] as $stars => $count) {
            $distribution[] = ['stars' => (int)$stars, 'count' => (int)$count];
        }

        return [
            'answers' => ['total' => (int)$results['answers']['total'], 'items' => $answerRows],
            'reviews' => [
                'total' => (int)$reviews['total'],
                'unrated' => (int)$reviews['unrated'],
                'distribution' => $distribution,
                'facets' => $facets,
                'items' => $reviewRows
            ],
            'variants' => array_map(
                fn (array $variant): array => $this->fields($variant, ['product_id', 'sku', 'name']),
                $results['variants']
            ),
            'knowledge' => array_map(
                fn (array $entry): array => $this->fields($entry, ['entry_id', 'question', 'answer', 'revision', 'updated_at']),
                $results['knowledge']
            )
        ];
    }

    private function fields(array $row, array $fields): array
    {
        return array_intersect_key($row, array_fill_keys($fields, true));
    }
}
