<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Recommendations;

use KramKit\ProductReviews\Model\Questions;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Review\Model\Review;

class Sources
{
    public const DAYS = 365;
    public const LIMIT = 80;
    public const FIELD_LIMIT = 2000;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Questions $questions
    ) {
    }

    /** @return list<array{id: int, kind: string, first: string, second: string}> */
    public function read(int $productId, int $storeId, bool $reviewsEnabled, bool $lock = false): array
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(...);
        $cutoff = gmdate('Y-m-d H:i:s', time() - self::DAYS * 86400);
        $fieldLimit = self::FIELD_LIMIT;
        $result = [];
        if ($reviewsEnabled) {
            $entity = $db->select()->from($table('review_entity'), 'entity_id')
                ->where('entity_code = ?', Review::ENTITY_PRODUCT_CODE)->limit(1);
            // Pick one store-local detail per review so the limit applies to independent sources.
            $detail = $db->select()->from(['candidate' => $table('review_detail')], new Expression('MIN(detail_id)'))
                ->where('candidate.review_id = r.review_id')->where('candidate.store_id = ?', $storeId);
            $reviews = $db->select()->from(['r' => $table('review')], ['id' => 'review_id'])
                ->join(['s' => $table('review_store')], 's.review_id = r.review_id', [])
                ->join(['d' => $table('review_detail')], 'd.detail_id = (' . $detail . ')', [
                    'first' => new Expression("LEFT(d.title, $fieldLimit)"),
                    'second' => new Expression("LEFT(d.detail, $fieldLimit)")
                ])
                ->where('r.entity_pk_value = ?', $productId)->where('r.entity_id = ?', $entity)
                ->where('r.status_id = ?', Review::STATUS_APPROVED)->where('s.store_id = ?', $storeId)
                ->where('r.created_at >= ?', $cutoff)
                ->order(['r.created_at DESC', 'r.review_id DESC'])
                ->limit(self::LIMIT)->forUpdate($lock);
            foreach ($db->fetchAll($reviews) as $row) {
                $id = (int)$row['id'];
                $result['review:' . $id] ??= [
                    'id' => $id, 'kind' => 'review', 'first' => (string)$row['first'], 'second' => (string)$row['second']
                ];
            }
        }

        $answers = $this->questions->publicQuery([$productId], $storeId)
            ->columns([
                'id' => 'question_id',
                'first' => new Expression("LEFT(question, $fieldLimit)"),
                'second' => new Expression("LEFT(answer, $fieldLimit)")
            ])
            // A reused answer remains one source even when staff linked several questions to it.
            ->where('source_id IS NULL')->where("TRIM(answer) <> ''")
            ->where('COALESCE(answered_at, updated_at) >= ?', $cutoff)
            ->order([new Expression('COALESCE(answered_at, updated_at) DESC'), 'question_id DESC'])
            ->limit(self::LIMIT)->forUpdate($lock);
        foreach ($db->fetchAll($answers) as $row) {
            $id = (int)$row['id'];
            $result['answer:' . $id] = [
                'id' => $id, 'kind' => 'answer', 'first' => (string)$row['first'], 'second' => (string)$row['second']
            ];
        }
        return array_values($result);
    }
}
