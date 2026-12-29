<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Migration;

use InvalidArgumentException;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Model\ScopeInterface;

class Catalog
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreRepositoryInterface $stores,
        private readonly ScopeConfigInterface $config,
        private readonly Normalize $normalize
    ) {
    }

    public function store(string $code): StoreInterface
    {
        try {
            $store = $this->stores->get($code);
        } catch (NoSuchEntityException) {
            throw new InvalidArgumentException('The mapped storefront store view does not exist.');
        }
        if ((int)$store->getId() < 1 || $store->getCode() !== $code) {
            throw new InvalidArgumentException('Provide the exact code of a storefront store view.');
        }
        return $store;
    }

    public function locale(StoreInterface $store): string
    {
        $locale = $this->config->getValue('general/locale/code', ScopeInterface::SCOPE_STORE, $store->getCode());
        return $this->normalize->language((string)$locale);
    }

    public function resolve(array $review, ?string $ratingCode): array
    {
        $store = $this->store($review['store']);
        $locale = $this->locale($store);
        if (!in_array($review['language'], [$locale, explode('-', $locale)[0]], true)) {
            throw new InvalidArgumentException('The review language does not match the mapped store locale.');
        }
        $product = $this->product($review['sku'], (int)$store->getWebsiteId());
        if ($review['variant_sku'] !== null) {
            $this->variant($product, $review['variant_sku'], (int)$store->getWebsiteId());
        }

        $votes = $review['native_votes'];
        $stars = $this->normalize->stars($review);
        if ($votes === [] && $stars !== null) {
            if ($ratingCode === null || trim($ratingCode) === '') {
                throw new InvalidArgumentException('Choose --rating-code for sources with a single overall rating.');
            }
            $votes[] = ['code' => $ratingCode, 'value' => $stars];
        }
        $storeId = (int)$store->getId();
        return [
            'store_id' => $storeId,
            'product_id' => (int)$product['entity_id'],
            'votes' => array_map(fn(array $vote): array => $this->rating($storeId, $vote), $votes),
        ];
    }

    private function product(string $sku, int $websiteId): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from(['p' => $this->resource->getTableName('catalog_product_entity')], ['entity_id', 'sku', 'type_id'])
            ->join(
                ['w' => $this->resource->getTableName('catalog_product_website')],
                'w.product_id = p.entity_id',
                []
            )->where('p.sku = ?', $sku)->where('w.website_id = ?', $websiteId);
        $matches = $connection->fetchAll($select);
        if (count($matches) !== 1 || $matches[0]['sku'] !== $sku) {
            throw new InvalidArgumentException('The exact SKU is missing or ambiguous on the mapped website.');
        }
        return $matches[0];
    }

    private function variant(array $product, string $sku, int $websiteId): void
    {
        $variant = $this->product($sku, $websiteId);
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName('catalog_product_relation'), 'child_id')
            ->where('parent_id = ?', $product['entity_id'])->where('child_id = ?', $variant['entity_id']);
        if ($product['type_id'] !== 'configurable' || !$connection->fetchOne($select)) {
            throw new InvalidArgumentException('The mapped variant is not a child of the configurable review SKU.');
        }
    }

    private function rating(int $storeId, array $vote): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from(['r' => $this->resource->getTableName('rating')], ['rating_id', 'rating_code'])
            ->join(['e' => $this->resource->getTableName('rating_entity')], 'e.entity_id = r.entity_id', [])
            ->join(['s' => $this->resource->getTableName('rating_store')], 's.rating_id = r.rating_id', [])
            ->join(
                ['o' => $this->resource->getTableName('rating_option')],
                'o.rating_id = r.rating_id',
                ['option_id', 'value']
            )->where('e.entity_code = ?', 'product')->where('r.is_active = ?', 1)
            ->where('s.store_id = ?', $storeId)->where('r.rating_code = ?', $vote['code'])
            ->where('o.value = ?', $vote['value']);
        $matches = $connection->fetchAll($select);
        if (count($matches) !== 1 || $matches[0]['rating_code'] !== $vote['code']) {
            throw new InvalidArgumentException('The rating code or option is missing, ambiguous or inactive for the mapped store.');
        }
        return $matches[0];
    }
}
