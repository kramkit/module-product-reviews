<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Helper\Product as ProductHelper;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Apply the product page visibility rules to direct search and question requests.
 */
class StorefrontProduct
{
    /**
     * @param Settings $settings
     * @param StoreManagerInterface $storeManager
     * @param ProductRepositoryInterface $products
     * @param ProductHelper $helper
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly StoreManagerInterface $storeManager,
        private readonly ProductRepositoryInterface $products,
        private readonly ProductHelper $helper
    ) {
    }

    /**
     * Ignore any client-provided store scope.
     *
     * @param mixed $id
     */
    public function get(mixed $id): ProductInterface
    {
        $productId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$this->settings->enabled() || !$productId) {
            throw new NoSuchEntityException(__('This product is unavailable.'));
        }
        $store = $this->storeManager->getStore();
        $product = $this->products->getById($productId, false, (int)$store->getId());
        if (!$this->helper->canShow($product) || !in_array($store->getWebsiteId(), $product->getWebsiteIds())) {
            throw new NoSuchEntityException(__('This product is unavailable.'));
        }

        return $product;
    }
}
