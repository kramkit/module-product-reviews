<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Api;

use KramKit\ProductReviews\Api\Data\TopicInterface;

class Topic implements TopicInterface
{
    public function __construct(private readonly array $row)
    {
    }

    public function getLabel(): string
    {
        return $this->row['label'];
    }

    public function getTerm(): string
    {
        return $this->row['term'];
    }

    public function getReviews(): int
    {
        return $this->row['reviews'];
    }

    public function getAnswers(): int
    {
        return $this->row['answers'];
    }
}
