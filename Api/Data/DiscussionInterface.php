<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Api\Data;

/** @api */
interface DiscussionInterface
{
    /** @return UnstructuredArray */
    public function getAnswers(): array;

    /** @return UnstructuredArray */
    public function getReviews(): array;

    /** @return UnstructuredArray */
    public function getVariants(): array;

    /** @return UnstructuredArray */
    public function getKnowledge(): array;
}
