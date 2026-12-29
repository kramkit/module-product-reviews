<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Block\Adminhtml;

use KramKit\ProductReviews\Model\Insights\Activity;
use KramKit\ProductReviews\Model\Insights\Report;
use KramKit\ProductReviews\Model\StoreAccess;
use Magento\Backend\Block\Template;
use Magento\Framework\AuthorizationInterface;
use Magento\Store\Model\StoreManagerInterface;

class Insights extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly Report $report,
        private readonly StoreAccess $access,
        private readonly Activity $activity,
        private readonly StoreManagerInterface $stores,
        private readonly AuthorizationInterface $permissions,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function results(): array
    {
        $options = [];
        foreach ($this->access->ids() as $id) {
            $store = $this->stores->getStore($id);
            $options[$id] = $store->getName() . ' (' . $store->getCode() . ')';
        }
        $request = $this->getRequest();
        $storeId = (int)filter_var(
            $request->getQueryValue('store_id', array_key_first($options)),
            FILTER_VALIDATE_INT
        );
        $storeId = isset($options[$storeId]) ? $storeId : 0;
        $sku = $request->getQueryValue('sku', '');
        $sku = is_string($sku) ? mb_substr(trim($sku), 0, 64) : '';
        $page = min(100000, max(1, (int)filter_var($request->getQueryValue('page'), FILTER_VALIDATE_INT)));
        return $this->report->page($storeId, $sku, $page) + [
            'stores' => $options, 'store_id' => $storeId, 'sku' => $sku, 'page' => $page,
            'enabled' => $this->activity->enabled($storeId),
            'suggestions' => $this->permissions->isAllowed('KramKit_ProductReviews::recommendations')
        ];
    }
}
