<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Config\Backend;

use KramKit\ProductReviews\Model\Support\Calendar;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;

class SupportCalendar extends Value
{
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        private readonly Calendar $calendar,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    public function beforeSave()
    {
        $value = $this->getValue() ?? '';
        if (!is_string($value)) {
            throw new LocalizedException(__('Enter the support calendar as text, one rule per line.'));
        }
        $this->calendar->parse($value, 'UTC');
        return parent::beforeSave();
    }
}
