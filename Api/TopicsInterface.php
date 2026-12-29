<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Api;

/** @api */
interface TopicsInterface
{
    /**
     * Read matching review and answer counts for the current store's topic links.
     *
     * @param int $productId
     * @param int $variant
     * @return \KramKit\ProductReviews\Api\Data\TopicInterface[]
     */
    public function read(int $productId, int $variant = 0): array;
}
