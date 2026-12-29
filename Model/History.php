<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model;

use Magento\Framework\App\ResourceConnection;

class History
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function page(int $customer, int $store, int $page): array
    {
        $db = $this->resource->getConnection();
        $t = $this->resource->getTableName(...);
        $questions = $db->select()->from(['q' => $t(Questions::TABLE)], [
            'question_id', 'question', 'is_private', 'status', 'answer', 'created_at'
        ])->join(['p' => $t('catalog_product_entity')], 'p.entity_id = q.product_id', ['sku'])
            ->where('q.customer_id = ?', $customer)->where('q.store_id = ?', $store)
            ->order('question_id DESC')->limitPage($page, 20);
        $reports = $db->select()->from(['f' => $t('kramkit_review_report')], [
            'report_id', 'review_id', 'category', 'status', 'appeal'
        ])->join(['r' => $t('review')], 'r.review_id = f.review_id', ['product_id' => 'entity_pk_value'])
            ->where('f.customer_id = ?', $customer)->where('f.store_id = ?', $store)
            ->order('report_id DESC')->limitPage($page, 20);

        return ['questions' => $db->fetchAll($questions), 'reports' => $db->fetchAll($reports), 'page' => $page];
    }
}
