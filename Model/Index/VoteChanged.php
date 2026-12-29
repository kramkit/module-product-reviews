<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Index;

use Magento\Review\Model\ResourceModel\Rating\Option;

class VoteChanged
{
    public function __construct(private readonly ScoreState $state)
    {
    }

    public function afterAddVote(Option $subject, Option $result): Option
    {
        $this->state->invalidate();
        return $result;
    }
}
