<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * Current store view settings and page identities.
 */
class Settings
{
    public const CACHE_TAG = 'kk_product_questions';

    /**
     * @param ScopeConfigInterface $config
     */
    public function __construct(private readonly ScopeConfigInterface $config)
    {
    }

    public function value(string $name, int $storeId): mixed
    {
        return $this->config->getValue('kramkit_reviews/general/' . $name, ScopeInterface::SCOPE_STORE, $storeId);
    }

    public function timezone(int $storeId): string
    {
        return (string)$this->config->getValue('general/locale/timezone', ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * Check the current storefront switch.
     */
    public function enabled(): bool
    {
        return $this->config->isSetFlag('kramkit_reviews/general/enabled', ScopeInterface::SCOPE_STORE);
    }

    /**
     * Only the question form uses this guest policy.
     */
    public function allowGuests(): bool
    {
        return $this->config->isSetFlag('kramkit_reviews/general/allow_guests', ScopeInterface::SCOPE_STORE);
    }

    /**
     * Invalidate one product in one store view.
     *
     * @param int $productId
     * @param int $storeId
     */
    public function productTag(int $productId, int $storeId): string
    {
        return self::CACHE_TAG . '_' . $storeId . '_' . $productId;
    }
}
