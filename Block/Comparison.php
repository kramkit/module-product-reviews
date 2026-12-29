<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Block;

use Magento\Framework\View\Element\Template;

class Comparison extends Template
{
    public function productUrl(): string
    {
        $product = $this->getData('product');
        return $product->getUrlModel()->getUrl($product, [
            '_scope_to_url' => true,
            '_ignore_category' => true,
            '_nosid' => true,
            '_fragment' => 'product-questions'
        ]);
    }

    public function pickerHtml(): string
    {
        $picker = $this->getChildBlock('picker');
        $picker->setData([
            'product_id' => (int)$this->getData('product')->getId(),
            'variants' => $this->getData('children'),
            'store_code' => $this->getData('store_code'),
            'pair' => $this->getData('pair')
        ]);
        return $picker->toHtml();
    }

    public function reviewUrl(int $variant, int $reviewId, int $stars): string
    {
        return $this->searchUrl($variant, ['stars' => $stars], 'kr-review-' . $reviewId);
    }

    public function answerUrl(int $variant, int $questionId, int $page): string
    {
        return $this->searchUrl($variant, ['questions_page' => $page], 'kr-answer-' . $questionId);
    }

    private function searchUrl(int $variant, array $filters, string $fragment): string
    {
        $term = (string)$this->getData('term');
        if ($term !== '') {
            $filters['term'] = $term;
        }
        return $this->getUrl('kramkit_reviews/question/search', [
            '_scope_to_url' => true,
            '_nosid' => true,
            '_query' => $filters + [
                'product_id' => (int)$this->getData('product')->getId(),
                'variant' => $variant,
                '___store' => $this->getData('store_code')
            ],
            '_fragment' => $fragment
        ]);
    }

    public function excerpt(string $value, int $limit = 220): string
    {
        $text = trim(preg_replace('/[\p{Z}\s]+/u', ' ', $value) ?? '');
        return grapheme_strlen($text) > $limit ? grapheme_substr($text, 0, $limit) . '…' : $text;
    }
}
