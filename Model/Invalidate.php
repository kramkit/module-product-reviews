<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model;

use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Indexer\CacheContextFactory;

class Invalidate
{
    public function __construct(
        private readonly Settings $settings,
        private readonly CacheContextFactory $contexts,
        private readonly ManagerInterface $events
    ) {
    }

    public function product(int $productId): void
    {
        $context = $this->contexts->create();
        $context->registerTags([Settings::CACHE_TAG . '_product_' . $productId]);
        $this->events->dispatch('clean_cache_by_tags', ['object' => $context]);
    }

    public function pages(int $productId = 0, int $storeId = 0): void
    {
        $context = $this->contexts->create();
        $context->registerTags([$productId && $storeId
            ? $this->settings->productTag($productId, $storeId)
            : Settings::CACHE_TAG]);
        $this->events->dispatch('clean_cache_by_tags', ['object' => $context]);
    }
}
