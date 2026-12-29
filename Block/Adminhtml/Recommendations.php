<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Block\Adminhtml;

use KramKit\ProductReviews\Model\Recommendations\Service;
use KramKit\ProductReviews\Model\StoreAccess;
use Magento\Backend\Block\Template;
use Magento\Catalog\Model\Product\Attribute\Backend\Sku;
use Magento\Store\Model\StoreManagerInterface;

class Recommendations extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly Service $recommendations,
        private readonly StoreAccess $access,
        private readonly StoreManagerInterface $stores,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /** @return array<int, \Magento\Framework\Phrase> */
    public function getStoreOptions(): array
    {
        $options = [];
        foreach ($this->access->ids() as $id) {
            $store = $this->stores->getStore($id);
            if ($store->getIsActive()) {
                $options[$id] = __('%1 (%2)', $store->getName(), $store->getCode());
            }
        }
        return $options;
    }

    public function getSelectedStoreId(): int
    {
        return filter_var($this->getRequest()->getQueryValue('store_id'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]) ?: 0;
    }

    public function getSelectedSku(): string
    {
        $sku = $this->getRequest()->getQueryValue('sku');
        return is_string($sku) && strlen($sku) <= Sku::SKU_MAX_LENGTH * 4 && mb_check_encoding($sku, 'UTF-8') ? $sku : '';
    }

    public function getPreview(int $storeId, string $sku): array
    {
        return $this->recommendations->preview($storeId, $sku);
    }
}
