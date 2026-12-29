<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Collection;

use Magento\Framework\Data\OptionSourceInterface;

class AudienceOptions implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => 'none', 'label' => __('Nobody')],
            ['value' => 'customer', 'label' => __('Registered Buyers')],
            ['value' => 'guest', 'label' => __('Guest Buyers')],
            ['value' => 'all', 'label' => __('Guest and Registered Buyers')],
        ];
    }
}
