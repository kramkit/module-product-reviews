<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Api;

use KramKit\ProductReviews\Api\Data\DiscussionInterface as DiscussionDataInterface;
use KramKit\ProductReviews\Api\DiscussionInterface;
use Magento\Framework\Webapi\Rest\Response;

class Discussion implements DiscussionInterface
{
    public function __construct(
        private readonly Results $results,
        private readonly Response $response
    ) {
    }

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
    ): DiscussionDataInterface {
        $this->response->setHeader('Cache-Control', 'private, no-store, max-age=0', true);
        return new DiscussionData($this->results->read($productId, [
            'term' => $term,
            'stars' => $stars,
            'questions_page' => $questionsPage,
            'reviews_page' => $reviewsPage,
            'variant' => $variant,
            'sort' => $sort,
            'media' => $media,
            'prompt' => $prompt
        ]));
    }
}
