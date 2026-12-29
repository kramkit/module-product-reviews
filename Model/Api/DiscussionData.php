<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Api;

use KramKit\ProductReviews\Api\Data\DiscussionInterface;

class DiscussionData implements DiscussionInterface
{
    public function __construct(private readonly array $data)
    {
    }

    public function getAnswers(): array
    {
        return $this->data['answers'];
    }

    public function getReviews(): array
    {
        return $this->data['reviews'];
    }

    public function getVariants(): array
    {
        return $this->data['variants'];
    }

    public function getKnowledge(): array
    {
        return $this->data['knowledge'];
    }
}
