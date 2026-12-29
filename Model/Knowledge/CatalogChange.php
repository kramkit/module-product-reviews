<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Knowledge;

use KramKit\ProductReviews\Model\Invalidate;
use Magento\Catalog\Model\Product\Action;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

class CatalogChange implements ObserverInterface
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Invalidate $invalidate
    ) {
    }

    public function execute(Observer $observer): void
    {
        $product = $observer->getEvent()->getProduct();
        if ($product) {
            $this->changed([(int)$product->getId()]);
            return;
        }
        $skus = array_filter(array_column((array)$observer->getEvent()->getBunch(), 'sku'));
        if ($skus !== []) {
            $db = $this->resource->getConnection();
            $table = $this->resource->getTableName('catalog_product_entity');
            $this->changed($db->fetchCol($db->select()->from($table, 'entity_id')->where('sku IN (?)', $skus)));
        }
    }

    public function afterUpdateAttributes(Action $subject, Action $result, array $productIds): Action
    {
        $this->changed($productIds);
        return $result;
    }

    private function changed(array $products): void
    {
        if ($products === []) {
            return;
        }
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(Library::SCOPE);
        $rows = $db->fetchAll($db->select()->from($table, ['product_id', 'store_id'])
            ->where('product_id IN (?)', $products)->where('state = ?', 'published')
            ->group(['product_id', 'store_id'])->limit(41));
        if (count($rows) > 40) {
            $this->invalidate->pages();
            return;
        }
        foreach ($rows as $row) {
            $this->invalidate->pages((int)$row['product_id'], (int)$row['store_id']);
        }
    }
}
