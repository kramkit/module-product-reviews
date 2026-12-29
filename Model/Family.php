<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model;

use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

/** A parent may opt in to its reviewed children. A child never inherits another SKU's evidence. */
class Family
{
    public const TABLE = 'kramkit_review_family';
    private array $scopes = [];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $stores,
        private readonly CollectionFactory $products,
        private readonly Invalidate $invalidate
    ) {
    }

    public function preview(int $productId, int $storeId): array
    {
        $store = $this->stores->getStore($storeId);
        if ($storeId < 1 || !$store->isActive()) {
            throw new LocalizedException(__('Choose an active store view.'));
        }
        $db = $this->resource->getConnection();
        $rows = $db->fetchCol($db->select()->from(
            $this->resource->getTableName('catalog_product_super_link'),
            ['product_id']
        )->where('parent_id = ?', $productId));
        $collection = $this->products->create()->setStoreId($storeId)
            ->addStoreFilter($store)->addIdFilter([...$rows, $productId])
            ->addAttributeToFilter('status', Status::STATUS_ENABLED)
            ->addAttributeToSelect('name');
        $children = [];
        $parent = null;
        foreach ($collection as $product) {
            $data = ['product_id' => (int)$product->getId(), 'sku' => $product->getSku(), 'name' => $product->getName()];
            if ($data['product_id'] === $productId && $product->getTypeId() === 'configurable') {
                $parent = $data;
            } else {
                $children[$data['product_id']] = $data;
            }
        }
        ksort($children);
        $result = ['store_id' => $storeId, 'parent' => $parent, 'count' => count($children), 'children' => $children];
        return $result + ['fingerprint' => hash('sha256', json_encode($result, JSON_THROW_ON_ERROR))];
    }

    public function configure(int $productId, int $storeId, string $fingerprint): void
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        if ($fingerprint === 'off') {
            $db->delete($table, ['product_id = ?' => $productId, 'store_id = ?' => $storeId]);
        } else {
            $plan = $this->preview($productId, $storeId);
            if (!$plan['parent'] || !$plan['count'] || !hash_equals($plan['fingerprint'], $fingerprint)) {
                throw new LocalizedException(__('Review the current parent, store and children before enabling sharing.'));
            }
            $db->insertOnDuplicate($table, [
                'store_id' => $storeId, 'product_id' => $productId, 'fingerprint' => $fingerprint
            ], ['fingerprint']);
        }
        $this->scopes = [];
        $this->invalidate->pages($productId, $storeId);
    }

    public function variants(int $productId, int $storeId): array
    {
        $key = $storeId . '-' . $productId;
        if (!isset($this->scopes[$key])) {
            $db = $this->resource->getConnection();
            $fingerprint = $db->fetchOne($db->select()->from($this->resource->getTableName(self::TABLE), 'fingerprint')
                ->where('store_id = ?', $storeId)->where('product_id = ?', $productId));
            $this->scopes[$key] = [];
            if ($fingerprint) {
                $plan = $this->preview($productId, $storeId);
                if ($plan['parent'] && hash_equals($fingerprint, $plan['fingerprint'])) {
                    $this->scopes[$key] = [$productId => $plan['parent']] + $plan['children'];
                }
            }
        }
        return $this->scopes[$key];
    }

    public function ids(int $productId, int $storeId, int $selected): array
    {
        $variants = $this->variants($productId, $storeId);
        if (!$selected) {
            return $variants ? array_keys($variants) : [$productId];
        }
        if ($selected !== $productId && !isset($variants[$selected])) {
            throw new LocalizedException(__('This variant is unavailable.'));
        }
        return [$selected];
    }
}
