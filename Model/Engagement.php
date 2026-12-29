<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

class Engagement
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreAccess $access,
        private readonly PurchaseEvidence $evidence,
        private readonly Text $text,
        private readonly Invalidate $invalidate
    ) {
    }

    public function queue(int $page, int $reviewId): array
    {
        $db = $this->resource->getConnection();
        $t = $this->resource->getTableName(...);
        $stores = $this->access->ids() ?: [0];
        $reviews = $db->select()->from(['r' => $t('review')], ['review_id', 'product_id' => 'entity_pk_value'])
            ->join(['s' => $t('review_store')], 's.review_id = r.review_id', ['store_id'])
            ->join(['d' => $t('review_detail')], 'd.review_id = r.review_id', ['title','detail'])
            ->join(['e' => $t('review_entity')], 'e.entity_id = r.entity_id', [])
            ->joinLeft(
                ['f' => $t('kramkit_review_staff')],
                'f.review_id = r.review_id AND f.store_id = s.store_id',
                ['reply','featured','revision']
            )
            ->where("e.entity_code = 'product' AND r.status_id = 1")->where('s.store_id IN (?)', $stores)
            ->order(['r.review_id DESC', 's.store_id'])->limitPage($page, 15);
        $reports = $db->select()->from($t('kramkit_review_report'))->where('store_id IN (?)', $stores)
            ->where('status IN (?)', ['pending', 'appealed'])->order('report_id')->limit(50);
        if ($reviewId) {
            $reviews->where('r.review_id = ?', $reviewId);
            $reports->where('review_id = ?', $reviewId);
        }
        $rows = $db->fetchAll($reviews);
        $proof = [];
        foreach (array_unique(array_column($rows, 'store_id')) as $store) {
            $proof[$store] = $this->evidence->byReview(array_column($rows, 'review_id'), (int)$store);
        }
        $community = $db->select()->from(['c' => $t(Questions::COMMUNITY)])
            ->join(['q' => $t(Questions::TABLE)], 'q.question_id = c.question_id', ['question','store_id'])
            ->where('q.is_private = 0')->where('q.store_id IN (?)', $stores)
            ->where("q.status = 'published'")->order("c.status ASC")->order("c.contribution_id DESC")->limitPage($page, 15);
        return ['reviews' => $rows, 'reports' => $db->fetchAll($reports), 'proof' => $proof,
            'community' => $db->fetchAll($community)];
    }

    public function decide(array $form, int $admin): void
    {
        $store = (int)($form['store_id'] ?? 0);
        $id = (int)($form['id'] ?? 0);
        $rev = (int)($form['revision'] ?? 0);
        $type = $form['type'] ?? '';
        $status = $form['decision'] ?? '';
        $db = $this->resource->getConnection();
        $t = $this->resource->getTableName(...);
        if (!$this->access->allowed($store) || !$admin || !$id || !is_string($form['text'] ?? '')) {
            throw new LocalizedException(__('Check your permissions and store view.'));
        }
        $text = trim($form['text'] ?? '');
        $data = ['revision' => $rev + 1, 'admin_id' => $admin];
        $where = ['revision = ?' => $rev];
        if ($type === 'staff') {
            $table = $t('kramkit_review_staff');
            $keys = ['review_id' => $id, 'store_id' => $store];
            $data += ['reply' => $text === '' ? null : $this->text->answer($text),
                'featured' => (int)!empty($form['featured'])];
            $visible = $db->select()->from(['r' => $t('review')], 'review_id')
                ->join(['s' => $t('review_store')], 's.review_id = r.review_id', [])
                ->join(['e' => $t('review_entity')], 'e.entity_id = r.entity_id', [])
                ->where("e.entity_code = 'product' AND r.status_id = 1")
                ->where('s.store_id = ?', $store)->where('r.review_id = ?', $id);
            if (!$db->fetchOne($visible)) {
                throw new LocalizedException(__('This review is unavailable.'));
            }
            $where += ['review_id = ?' => $id, 'store_id = ?' => $store];
        } else {
            $report = $type === 'report';
            if (!in_array($type, ['report', 'community'], true)
                || !in_array($status, $report ? ['accepted', 'dismissed'] : ['published', 'declined'], true)
                || !$text || mb_strlen($text) > 64
            ) {
                throw new LocalizedException(__('Choose a decision and enter a reason up to 64 characters.'));
            }
            $data += ['status' => $status, 'reason' => $this->text->answer($text)];
            if ($report) {
                $table = $t('kramkit_review_report');
                $where += ['store_id = ?' => $store, 'report_id = ?' => $id, 'status IN (?)' => ['pending','appealed']];
            } else {
                $table = $t(Questions::COMMUNITY);
                $question = $db->select()->from($t(Questions::TABLE), 'question_id')
                    ->where('store_id = ?', $store)->where('is_private = 0')->where("status = 'published'");
                $where += ['contribution_id = ?' => $id, 'question_id IN (?)' => $question];
            }
        }
        try {
            $changed = isset($keys) && !$rev ? $db->insert($table, $data + $keys) : $db->update($table, $data, $where);
        } catch (\Magento\Framework\DB\Adapter\DuplicateException) {
            $changed = 0;
        }
        if ($changed !== 1) {
            throw new LocalizedException(__('This record changed. Reload it before trying again.'));
        }
        $this->invalidate->pages();
    }
}
