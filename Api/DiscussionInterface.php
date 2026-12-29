<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Api;

/** @api */
interface DiscussionInterface
{
    /**
     * Read approved product discussion and review facets in the current store.
     *
     * @param int $productId
     * @param string $term
     * @param int $stars
     * @param int $questionsPage
     * @param int $reviewsPage
     * @param int $variant
     * @param string $sort
     * @param string $media
     * @param string $prompt
     * @return \KramKit\ProductReviews\Api\Data\DiscussionInterface
     */
    public function read(
        int $productId,
        string $term = '',
        int $stars = 0,
        int $questionsPage = 1,
        int $reviewsPage = 1,
        int $variant = 0,
        string $sort = 'newest',
        string $media = '',
        string $prompt = ''
    ): Data\DiscussionInterface;
}
