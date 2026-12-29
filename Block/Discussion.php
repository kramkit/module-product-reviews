<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Block;

use KramKit\ProductReviews\Model\Filters;
use KramKit\ProductReviews\Model\Insights\Activity;
use KramKit\ProductReviews\Model\DiscussionService;
use KramKit\ProductReviews\Model\Family;
use KramKit\ProductReviews\Block\Media\Panel;
use KramKit\ProductReviews\Model\Settings;
use KramKit\ProductReviews\Model\Topics\Configuration;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Block\Product\Context;
use Magento\Customer\Model\Context as CustomerContext;
use Magento\Customer\Model\Url as CustomerUrl;
use Magento\Framework\App\Http\Context as HttpContext;
use Magento\Framework\DataObject\IdentityInterface;
use Magento\Framework\View\Element\Template;
use Magento\Review\Model\Review;
use Magento\Review\Model\Review\Config as ReviewConfig;

/**
 * The cached product tab and uncached search results use the same public renderer.
 */
class Discussion extends Template implements IdentityInterface
{
    /**
     * @param Context $productContext
     * @param DiscussionService $service
     * @param Family $family
     * @param ReviewConfig $reviewConfig
     * @param Settings $settings
     * @param HttpContext $httpContext
     * @param CustomerUrl $customerUrl
     * @param Configuration $topics
     * @param Activity $activity
     * @param array $data
     */
    public function __construct(
        private readonly Context $productContext,
        private readonly DiscussionService $service,
        private readonly Family $family,
        private readonly ReviewConfig $reviewConfig,
        private readonly Settings $settings,
        private readonly HttpContext $httpContext,
        private readonly CustomerUrl $customerUrl,
        private readonly Configuration $topics,
        private readonly Activity $activity,
        array $data = []
    ) {
        parent::__construct($productContext, $data);
    }

    /**
     * A search request supplies its own validated product.
     */
    public function product(): ?ProductInterface
    {
        return $this->getData('product') ?? $this->productContext->getRegistry()->registry('current_product');
    }

    /**
     * Never take search parameters from the cacheable product page request.
     */
    public function filters(): array
    {
        return $this->getData('filters') ?? Filters::DEFAULTS;
    }

    /**
     * Use the same template for the initial page, AJAX and plain GET search.
     */
    public function resultsHtml(): string
    {
        return $this->fetchView($this->getTemplateFile('KramKit_ProductReviews::results.phtml'));
    }

    /**
     * Keep search and pagination scope identical for both sources.
     */
    public function results(): array
    {
        return $this->service->page((int)$this->product()->getId(), $this->filters());
    }

    public function media(array $items): Panel
    {
        $panel = $this->getLayout()->createBlock(Panel::class);
        $panel->prepare(array_column($items, 'review_id'), $this->storeId(), (int)$this->product()->getId());
        return $panel;
    }

    /** Return only configured phrases. Counts are requested when the shopper opens the topic list. */
    public function topics(): array
    {
        return $this->topics->get($this->storeId());
    }

    public function measurementUrl(): string
    {
        return $this->activity->enabled($this->storeId())
            ? $this->getUrl('kramkit_reviews/question/measure', [
                '_nosid' => true, '_query' => ['___store' => $this->storeCode()]
            ])
            : '';
    }

    public function receipt(array $results): string
    {
        return $this->activity->prepare(
            (int)$this->product()->getId(),
            $this->filters()['term'],
            (string)$this->getData('search_action'),
            $results
        );
    }

    public function comparisonPicker(array $variants): string
    {
        return $this->getLayout()->createBlock(Template::class)->setData([
            'product_id' => (int)$this->product()->getId(), 'variants' => $variants, 'store_code' => $this->storeCode()
        ])->setTemplate('KramKit_ProductReviews::comparison-picker.phtml')->toHtml();
    }

    public function storeId(): int
    {
        return (int)$this->_storeManager->getStore()->getId();
    }

    public function storeCode(): string
    {
        return (string)$this->_storeManager->getStore()->getCode();
    }

    public function signedIn(): bool
    {
        return (bool)$this->httpContext->getValue(CustomerContext::CONTEXT_AUTH);
    }

    /**
     * Preserve the other list when navigating one source.
     *
     * @param array $changes
     */
    public function resultsUrl(array $changes = []): string
    {
        $query = array_replace($this->filters(), $changes);
        $query['___store'] = $this->storeCode();
        $query['product_id'] = (int)$this->product()->getId();
        return $this->getUrl('kramkit_reviews/question/search', ['_query' => $query, '_fragment' => 'kr-results']);
    }

    /**
     * Return only applicable page links.
     *
     * @param string $key
     * @param int $total
     */
    public function pages(string $key, int $total): array
    {
        $current = $this->filters()[$key];
        $last = max(1, (int)ceil($total / Filters::PAGE_SIZE));
        if ($current === 1 && $last === 1) {
            return [];
        }

        return [
            'previous' => $current > 1 ? $this->resultsUrl([$key => min($current - 1, $last)]) : null,
            'next' => $current < $last ? $this->resultsUrl([$key => $current + 1]) : null,
            'label' => __('Page %1 of %2', $current, $last)
        ];
    }

    /**
     * Respect the native catalog switch independently of Q&A.
     */
    public function reviewsEnabled(): bool
    {
        return $this->reviewConfig->isEnabled();
    }

    /**
     * Read Magento's public authentication context on cacheable pages.
     */
    public function canAsk(): bool
    {
        return $this->settings->allowGuests() || $this->httpContext->getValue(CustomerContext::CONTEXT_AUTH);
    }

    /**
     * Provide a storefront sign-in link when guest questions are disabled.
     */
    public function loginUrl(): string
    {
        return $this->customerUrl->getLoginUrl();
    }

    /**
     * Include the feature tag even if the tab is currently switched off.
     */
    public function getIdentities(): array
    {
        $tags = [Settings::CACHE_TAG];
        if ($this->settings->enabled() && $this->product()) {
            foreach ($this->family->ids((int)$this->product()->getId(), $this->storeId(), 0) as $id) {
                $tags[] = $this->settings->productTag((int)$id, $this->storeId());
                $tags[] = Settings::CACHE_TAG . '_product_' . $id;
                $tags[] = 'cat_p_' . $id;
            }
            $tags[] = Review::CACHE_TAG;
        }

        return $tags;
    }

    /**
     * Omit the tab entirely while disabled.
     */
    protected function _toHtml(): string
    {
        return $this->settings->enabled() && $this->product() ? parent::_toHtml() : '';
    }
}
