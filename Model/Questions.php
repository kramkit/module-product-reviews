<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model;

use KramKit\ProductReviews\Model\Support\Teams;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Exception\LocalizedException;

class Questions
{
    public const TABLE = 'kramkit_product_question';
    public const HISTORY = 'kramkit_question_moderation';
    public const COMMUNITY = 'kramkit_question_community';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Text $text,
        private readonly Family $family,
        private readonly Teams $teams
    ) {
    }

    public function submit(
        int $productId,
        int $storeId,
        string $input,
        int $customerId = 0,
        bool $private = false,
        bool $notify = false
    ): void {
        if (($private || $notify) && $customerId < 1) {
            throw new LocalizedException(__('Sign in to use private questions or answer notifications.'));
        }
        $question = $this->text->question($input);
        $db = $this->resource->getConnection();
        $teams = $this->teams->get($storeId);
        $team = null;
        if ($teams) {
            $sku = $db->fetchOne($db->select()->from($this->resource->getTableName('catalog_product_entity'), 'sku')
                ->where('entity_id = ?', $productId));
            $team = $this->teams->match($teams, (string)$sku);
        }
        $db->insertOnDuplicate(
            $this->resource->getTableName(self::TABLE),
            [
                'product_id' => $productId,
                'store_id' => $storeId,
                'question' => $question,
                'team_code' => $team,
                'customer_id' => $customerId ?: null,
                'is_private' => (int)$private,
                'notify' => (int)$notify,
                'signature' => $this->signature($question, $customerId, $private)
            ],
            ['signature']
        );
    }

    public function signature(string $question, int $customerId, bool $private): string
    {
        $audience = $customerId ? $customerId . '/' . (int)$private . '/' : '';
        return hash('sha256', $audience . mb_convert_case($question, MB_CASE_FOLD, 'UTF-8'));
    }

    /** Share the approved audience across literal searches, topic counts and suggested answers. */
    public function publicQuery(array $products, int $storeId): Select
    {
        return $this->resource->getConnection()->select()
            ->from($this->resource->getTableName(self::TABLE), [])
            ->where('product_id IN (?)', $products)
            ->where('store_id = ?', $storeId)->where('is_private = 0')
            ->where('status = ?', 'published')->where('answer IS NOT NULL');
    }

    public function published(
        int $productId,
        int $storeId,
        string $term,
        int $page,
        int $pageSize,
        int $variant = 0
    ): array {
        $db = $this->resource->getConnection();
        $query = $this->publicQuery($this->family->ids($productId, $storeId, $variant), $storeId);
        if ($term !== '') {
            $query->where("question LIKE ? ESCAPE '!' OR answer LIKE ? ESCAPE '!'", $this->text->contains($term));
        }
        $count = clone $query;
        $total = (int)$db->fetchOne($count->columns(new Expression('COUNT(*)')));
        $items = [];
        if ($total > 0) {
            $items = $db->fetchAll($query->columns([
                'question_id', 'product_id', 'question', 'answer', 'source_id', 'source_revision',
                'updated_at' => new Expression('COALESCE(answered_at, updated_at)')
            ])->order('question_id DESC')->limitPage(max(1, $page), max(1, min(20, $pageSize))));
        }
        if ($items) {
            $community = $db->fetchAll($db->select()->from(
                $this->resource->getTableName(self::COMMUNITY),
                ['question_id','contribution_id','answer','disclosure']
            )
                ->where('question_id IN (?)', array_column($items, 'question_id'))->where('status IN (?)', ['published', 'escalated'])
                ->order('contribution_id DESC')->limit(60));
            $byQuestion = [];
            foreach ($community as $row) {
                $byQuestion[$row['question_id']][] = $row;
            }
            foreach ($items as &$item) {
                $item['community'] = $byQuestion[$item['question_id']] ?? [];
            }
            unset($item);
        }
        return ['total' => $total, 'items' => $items];
    }
}
