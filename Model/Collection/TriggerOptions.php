<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Collection;

use Magento\Framework\Data\OptionSourceInterface;

class TriggerOptions implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => 'shipment', 'label' => __('Shipment')],
            ['value' => 'delivery', 'label' => __('Confirmed Delivery')],
        ];
    }
}
