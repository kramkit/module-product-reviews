<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Collection;

use Magento\Framework\Data\OptionSourceInterface;

class TransportOptions implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => 'off', 'label' => __('Off')],
            ['value' => 'sink', 'label' => __('Local Test Sink')],
            ['value' => 'mail', 'label' => __('Magento Email')],
        ];
    }
}
