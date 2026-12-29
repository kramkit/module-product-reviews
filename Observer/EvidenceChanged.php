<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Observer;

use KramKit\ProductReviews\Model\Invalidate;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/** Clear only affected catalog pages on changes to order evidence. */
class EvidenceChanged implements ObserverInterface
{
    public function __construct(private readonly Invalidate $invalidate)
    {
    }

    public function execute(Observer $observer): void
    {
        $event = $observer->getEvent();
        $object = $event->getData('object') ?? $event->getData('data_object')
            ?? $event->getData('item') ?? $event->getData('order');
        if ($object instanceof \Magento\Sales\Model\Order\Item) {
            $this->invalidate->product((int)$object->getProductId());
        } elseif ($object instanceof \Magento\Sales\Model\Order) {
            if ($object->getOrigData('state') !== $object->getState()
                || $object->getOrigData('customer_id') !== $object->getCustomerId()
            ) {
                foreach ($object->getAllItems() as $item) {
                    $this->invalidate->product((int)$item->getProductId());
                }
            }
        } else {
            $this->invalidate->pages();
        }
    }
}
