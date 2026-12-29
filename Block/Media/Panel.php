<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Block\Media;

use KramKit\ProductReviews\Model\Media\Gallery;
use KramKit\ProductReviews\Model\Media\Prompts;
use KramKit\ProductReviews\Model\Media\Scope;
use Magento\Framework\Phrase;
use Magento\Framework\View\Element\Template;

class Panel extends Template
{
    private array $loaded = [];

    public function __construct(
        Template\Context $context,
        private readonly Gallery $gallery,
        private readonly Scope $scope,
        private readonly Prompts $prompts,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Render a batch gallery and a link to the private contribution page.
     */
    public function render(array $reviewIds, int $productId, int $storeId): string
    {
        if (!$this->scope->enabled($storeId)) {
            return '';
        }
        $items = $this->gallery->byReview($reviewIds, $storeId);
        foreach ($items as $reviewId => $entry) {
            $items[$reviewId]['media'] = array_filter(
                $entry['media'],
                static fn (array $item): bool => (int)$item['product_id'] === $productId
            );
        }
        $this->setData('contributions', $items)->setData('contribution_url', $this->contributionUrl($productId, $storeId));
        return $this->renderTemplate();
    }

    /**
     * Batch-load contributions before rendering them inline in each review.
     */
    public function prepare(array $reviewIds, int $storeId, int $parentId = 0): void
    {
        $this->loaded[$storeId] = $this->gallery->byReview($reviewIds, $storeId, $parentId);
    }

    public function renderReview(int $reviewId, int $productId, int $storeId): string
    {
        if (!isset($this->loaded[$storeId])) {
            $this->prepare([$reviewId], $storeId);
        }
        $data = $this->loaded[$storeId][$reviewId] ?? [];
        if (!$data) {
            return '';
        }
        $data['media'] = array_filter(
            $data['media'],
            static fn (array $item): bool => (int)$item['product_id'] === $productId
        );
        $this->setData('contributions', [$reviewId => $data])->setData('contribution_url', '');
        return $this->renderTemplate();
    }

    public function contributionUrl(int $productId, int $storeId): string
    {
        return $this->scope->enabled($storeId)
            ? $this->getUrl('kramkit_reviews/media/index', ['product_id' => $productId, '_scope_to_url' => true])
            : '';
    }

    public function label(string $key): Phrase
    {
        return $this->prompts->label($key);
    }

    public function unit(string $key, string $unit): string
    {
        return isset($this->prompts->units($key)[$unit]) ? (string)$this->prompts->units($key)[$unit] : '';
    }

    private function renderTemplate(): string
    {
        return $this->fetchView($this->getTemplateFile('KramKit_ProductReviews::media/panel.phtml'));
    }
}
