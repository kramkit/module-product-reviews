<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Store\Model\StoreManagerInterface;

class RelatedAnswers
{
    public function __construct(
        private readonly StorefrontProduct $products,
        private readonly StoreManagerInterface $stores,
        private readonly ResourceConnection $resource,
        private readonly Family $family,
        private readonly Questions $questions,
        private readonly QuestionTerms $terms,
        private readonly Text $text
    ) {
    }

    /** Look across all public questions in the selected product scope without saving a draft. */
    public function find(mixed $id, int $variant, string $draft): array
    {
        $product = $this->products->get($id);
        $storeId = (int)$this->stores->getStore()->getId();
        $productId = (int)$product->getId();
        $ids = $this->family->ids($productId, $storeId, $variant);
        $words = $this->terms->extract($this->text->question($draft));
        if (!$words) {
            return [];
        }

        $scores = [];
        $bind = [];
        foreach ($words as $i => $word) {
            $bind['question_' . $i] = $bind['answer_' . $i] = $word;
            $scores[] = "(CASE WHEN LOCATE(:question_{$i}, question) > 0 THEN 2"
                . " WHEN LOCATE(:answer_{$i}, answer) > 0 THEN 1 ELSE 0 END)";
        }
        $query = $this->questions->publicQuery($ids, $storeId)->columns([
            'product_id', 'question', 'answer', 'question_id',
            'relevance' => new Expression(implode(' + ', $scores))
        ])->having('relevance > 0')->order(['relevance DESC', 'question_id DESC'])->limit(3);
        $variants = $this->family->variants($productId, $storeId);
        $matches = [];
        foreach ($this->resource->getConnection()->fetchAll($query, $bind) as $row) {
            $matches[] = [
                'question' => $row['question'],
                'answer' => $row['answer'],
                'sku' => $variants[$row['product_id']]['sku'] ?? ''
            ];
        }
        return $matches;
    }
}
