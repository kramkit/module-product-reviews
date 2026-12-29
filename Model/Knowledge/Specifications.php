<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Knowledge;

use InvalidArgumentException;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Helper\Product as ProductHelper;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Model\ScopeInterface;

class Specifications
{
    public function __construct(
        private readonly ProductRepositoryInterface $products,
        private readonly ProductHelper $helper,
        private readonly StoreRepositoryInterface $stores,
        private readonly ScopeConfigInterface $config
    ) {
    }

    public function fields(array $fields): array
    {
        $codes = [];
        foreach ($fields as $field) {
            if (!is_string($field) || !preg_match('/\A[a-z][a-z0-9_]{0,59}\z/D', $field)) {
                throw new InvalidArgumentException('Provide valid Magento product attribute codes.');
            }
            $codes[$field] = true;
        }
        if ($codes === [] || count($codes) > 20) {
            throw new InvalidArgumentException('Choose one to twenty product attributes that support this answer.');
        }
        $result = array_keys($codes);
        sort($result, SORT_STRING);
        return $result;
    }

    public function store(string|int $code): StoreInterface
    {
        $store = is_int($code) ? $this->stores->getById($code) : $this->stores->get($code);
        if ((int)$store->getId() < 1 || !$store->getIsActive() || (is_string($code) && $store->getCode() !== $code)) {
            throw new NoSuchEntityException(__('Choose an active storefront store view.'));
        }
        return $store;
    }

    public function product(string|int $identifier, StoreInterface $store): Product
    {
        $id = (int)$store->getId();
        $product = is_int($identifier)
            ? $this->products->getById($identifier, false, $id, true)
            : $this->products->get($identifier, false, $id, true);
        if (!$product instanceof Product || !$this->helper->canShow($product)
            || (is_string($identifier) && $product->getSku() !== $identifier)
            || !in_array((int)$store->getWebsiteId(), array_map('intval', $product->getWebsiteIds()), true)) {
            throw new NoSuchEntityException(__('The exact product is unavailable in this store view.'));
        }
        return $product;
    }

    public function locale(StoreInterface $store): string
    {
        return strtolower(str_replace('_', '-', (string)$this->config->getValue(
            'general/locale/code',
            ScopeInterface::SCOPE_STORE,
            $store->getCode()
        )));
    }

    public function snapshot(Product $product, StoreInterface $store, array $codes): array
    {
        $values = [];
        $configured = $product->getAttributes();
        foreach ($codes as $code) {
            if (!isset($configured[$code])) {
                throw new InvalidArgumentException('A tracked product attribute is unavailable in this product’s attribute set.');
            }
            $value = $product->getData($code);
            $values[$code] = ['value' => $this->value($value)];
            if ($value !== null && $value !== '' && $configured[$code]->usesSource()) {
                $attribute = $configured[$code];
                $storeId = $attribute->getStoreId();
                $attribute->setStoreId((int)$store->getId());
                try {
                    $values[$code]['label'] = $this->value($attribute->getSource()->getOptionText($value));
                } finally {
                    $attribute->setStoreId($storeId);
                }
            }
        }
        return [
            'product_id' => (int)$product->getId(),
            'sku' => $product->getSku(),
            'type' => $product->getTypeId(),
            'attribute_set_id' => (int)$product->getAttributeSetId(),
            'store_id' => (int)$store->getId(),
            'store' => $store->getCode(),
            'locale' => $this->locale($store),
            'attributes' => $values,
        ];
    }

    public static function digest(array $snapshot): string
    {
        ksort($snapshot['attributes'], SORT_STRING);
        return hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function value(mixed $value): array|string|bool|null
    {
        if (is_array($value)) {
            $items = array_map($this->value(...), $value);
            if (!array_is_list($items)) {
                ksort($items, SORT_STRING);
            }
            return $items;
        }
        if ($value === null || is_bool($value)) {
            return $value;
        }
        if (!is_scalar($value) && !$value instanceof \Stringable) {
            throw new InvalidArgumentException('A tracked product attribute does not have a readable specification value.');
        }
        return (string)$value;
    }
}
