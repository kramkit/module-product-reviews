<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Api;

/** @api */
interface ParticipationInterface
{
    /**
     * Submit a product contribution using the authorization context of this request.
     *
     * @param int $productId
     * @param string $action
     * @param string $question
     * @param bool $isPrivate
     * @param bool $notify
     * @param int $reviewId
     * @param string $category
     * @param int $reportId
     * @param string $text
     * @param int $questionId
     * @param string $disclosure
     * @param int $contributionId
     * @return string
     */
    public function submit(
        int $productId,
        string $action,
        string $question = '',
        bool $isPrivate = false,
        bool $notify = false,
        int $reviewId = 0,
        string $category = '',
        int $reportId = 0,
        string $text = '',
        int $questionId = 0,
        string $disclosure = '',
        int $contributionId = 0
    ): string;
}
