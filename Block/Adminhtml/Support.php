<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Block\Adminhtml;

use KramKit\ProductReviews\Model\StoreAccess;
use KramKit\ProductReviews\Model\Support\Report;
use Magento\Backend\Block\Template;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Phrase;
use Magento\Store\Model\StoreManagerInterface;

class Support extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly Report $report,
        private readonly StoreAccess $access,
        private readonly StoreManagerInterface $stores,
        private readonly AuthorizationInterface $authorization,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Load the report for exactly one permitted store view.
     */
    public function results(): array
    {
        $stores = [];
        foreach ($this->access->ids() as $id) {
            $store = $this->stores->getStore($id);
            $stores[(int)$id] = __('%1 (%2)', $store->getName(), $store->getCode());
        }
        $request = $this->getRequest();
        $storeId = (int)filter_var($request->getQueryValue('store_id', array_key_first($stores)), FILTER_VALIDATE_INT);
        $storeId = isset($stores[$storeId]) && $this->access->allowed($storeId) ? $storeId : 0;
        $periods = [7 => __('Last 7 days'), 30 => __('Last 30 days'), 90 => __('Last 90 days')];
        $days = (int)filter_var($request->getQueryValue('days', 30), FILTER_VALIDATE_INT);
        $days = isset($periods[$days]) ? $days : 30;
        $audiences = ['all' => __('All audiences'), 'public' => __('Public'), 'private' => __('Private')];
        $audience = $request->getQueryValue('audience', 'all');
        $audience = is_string($audience) && isset($audiences[$audience]) ? $audience : 'all';
        $sku = $request->getQueryValue('sku', '');
        $invalidSku = !is_string($sku) || !mb_check_encoding($sku, 'UTF-8') || mb_strlen(trim($sku)) > 64;
        $sku = $invalidSku ? '' : trim($sku);

        return [
            'stores' => $stores,
            'store_id' => $storeId,
            'periods' => $periods,
            'days' => $days,
            'audiences' => $audiences,
            'audience' => $audience,
            'sku' => $sku,
            'invalid_sku' => $invalidSku,
            'report' => $storeId && !$invalidSku ? $this->report->read($storeId, $days, $sku, $audience) : [],
            'queue_links' => $sku === '' && $this->authorization->isAllowed('KramKit_ProductReviews::moderate')
        ];
    }

    /**
     * Format elapsed and working durations from seconds.
     */
    public function duration(?float $seconds): Phrase
    {
        if ($seconds === null) {
            return __('—');
        }
        $seconds = max(0, (int)round($seconds));
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        if ($hours > 0) {
            return __('%1 h %2 min', $hours, $minutes);
        }
        return $minutes > 0 ? __('%1 min %2 sec', $minutes, $seconds % 60) : __('%1 sec', $seconds);
    }
}
