<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model;

use Magento\Framework\Exception\LocalizedException;

/**
 * Search criteria for the two independent result lists.
 */
class Filters
{
    public const PAGE_SIZE = 3;
    public const DEFAULTS = ['term' => '', 'stars' => 0, 'questions_page' => 1, 'reviews_page' => 1,
        'variant' => 0, 'sort' => 'newest', 'media' => '', 'prompt' => ''];

    /**
     * @param Text $text
     */
    public function __construct(private readonly Text $text)
    {
    }

    /**
     * Reject malformed values before they reach queries, links or templates.
     *
     * @param array $input
     */
    public function parse(array $input): array
    {
        $criteria = self::DEFAULTS;
        $term = $input['term'] ?? '';
        if (!is_string($term)) {
            throw new LocalizedException(__('Enter a search phrase.'));
        }
        $criteria['term'] = $this->text->search($term);
        foreach (['stars', 'questions_page', 'reviews_page'] as $name) {
            $options = $name === 'stars'
                ? ['min_range' => 0, 'max_range' => 5]
                : ['min_range' => 1, 'max_range' => 100000];
            $value = filter_var($input[$name] ?? $criteria[$name], FILTER_VALIDATE_INT, ['options' => $options]);
            if ($value === false) {
                throw new LocalizedException(__('Choose a valid rating and page.'));
            }
            $criteria[$name] = $value;
        }

        $variant = filter_var($input['variant'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($variant === false) {
            throw new LocalizedException(__('Select a valid variant.'));
        }
        $criteria['variant'] = $variant;
        foreach ([
            'sort' => ['newest', 'featured', 'helpful'],
            'media' => ['', '1', 'photo', 'video'],
            'prompt' => ['', ...Media\Prompts::KEYS]
        ] as $name => $allowed) {
            $value = $input[$name] ?? $criteria[$name];
            if (!in_array($value, $allowed, true)) {
                throw new LocalizedException(__('Choose an available review filter.'));
            }
            $criteria[$name] = $value;
        }
        return $criteria;
    }
}
