<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Observer\Index;

use KramKit\ProductReviews\Model\Index\ScoreState;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Review\Model\Rating;
use Magento\Review\Model\Rating\Option;
use Magento\Review\Model\Rating\Option\Vote;
use Magento\Review\Model\Review;

class Changed implements ObserverInterface
{
    public function __construct(private readonly ScoreState $state)
    {
    }

    public function execute(Observer $observer): void
    {
        $object = $observer->getData('object');
        if ($object instanceof Review || $object instanceof Rating || $object instanceof Option || $object instanceof Vote) {
            $this->state->invalidate();
        }
    }
}
