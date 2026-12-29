<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model;

use Magento\Store\Model\StoreManagerInterface;

class DiscussionService
{
    public function __construct(
        private readonly StorefrontProduct $products,
        private readonly StoreManagerInterface $stores,
        private readonly Filters $criteria,
        private readonly Questions $questions,
        private readonly ReviewReader $reviews,
        private readonly Knowledge\Library $knowledge,
        private readonly Family $family,
        private readonly Settings $settings
    ) {
    }

    public function read(int $productId, array $filters = []): array
    {
        $this->products->get($productId);
        return $this->page($productId, $this->criteria->parse($filters));
    }

    /** Product pages have already passed Magento's catalog authorization. */
    public function page(int $productId, array $filters): array
    {
        $store = (int)$this->stores->getStore()->getId();
        $variant = $filters['variant'];
        $answers = $this->questions->published(
            $productId,
            $store,
            $filters['term'],
            $filters['questions_page'],
            Filters::PAGE_SIZE,
            $variant
        );
        $reviews = $this->reviews->read(
            $productId,
            $store,
            $filters['term'],
            $filters['stars'],
            $filters['reviews_page'],
            Filters::PAGE_SIZE,
            $filters
        );
        return [
            'answers' => $answers,
            'reviews' => $reviews,
            'variants' => array_values($this->family->variants($productId, $store)),
            'knowledge' => $this->knowledge->published($variant ?: $productId, $store, $filters['term']),
            'highlights' => $this->settings->value('summaries', $store) && $filters === Filters::DEFAULTS
                ? $this->highlights($reviews) : []
        ];
    }

    private function highlights(array $reviews): array
    {
        $counts = $reviews['distribution'];
        $total = array_sum($counts);
        if ($total < 5) {
            return [];
        }
        $sources = [];
        foreach (['critical' => [1, 2, 3], 'positive' => [5, 4]] as $group => $ratings) {
            foreach ($ratings as $rating) {
                if ($counts[$rating]) {
                    $sources[$group] = $rating;
                    break;
                }
            }
        }
        return [
            'sample' => $total,
            'positive' => $counts[5] + $counts[4],
            'critical' => $counts[1] + $counts[2] + $counts[3],
            'confidence' => $total < 30 ? 'limited' : 'descriptive',
            'sources' => $sources
        ];
    }
}
