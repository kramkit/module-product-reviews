<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Api\Data;

/** @api */
interface TopicInterface
{
    /** @return string */
    public function getLabel(): string;

    /** @return string */
    public function getTerm(): string;

    /** @return int */
    public function getReviews(): int;

    /** @return int */
    public function getAnswers(): int;
}
