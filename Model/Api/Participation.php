<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Api;

use KramKit\ProductReviews\Api\ParticipationInterface;
use KramKit\ProductReviews\Model\Participation as ParticipationService;
use Magento\Framework\Webapi\Rest\Response;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Webapi\Exception;

class Participation implements ParticipationInterface
{
    public function __construct(
        private readonly ParticipationService $participation,
        private readonly CustomerAccess $access,
        private readonly Response $response
    ) {
    }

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
    ): string {
        $this->response->setHeader('Cache-Control', 'private, no-store, max-age=0', true);
        try {
            $customerId = $this->access->customerId($action);
            return $this->participation->submit($productId, $customerId, [
                'action' => $action,
                'question' => $question,
                'is_private' => $isPrivate,
                'notify' => $notify,
                'review_id' => $reviewId,
                'category' => $category,
                'report_id' => $reportId,
                'text' => $text,
                'question_id' => $questionId,
                'disclosure' => $disclosure,
                'contribution_id' => $contributionId
            ]);
        } catch (LocalizedException $exception) {
            if (in_array($exception->getCode(), [403, 429], true)) {
                throw new Exception(
                    new \Magento\Framework\Phrase($exception->getRawMessage(), $exception->getParameters()),
                    0,
                    $exception->getCode()
                );
            }
            throw $exception;
        }
    }
}
