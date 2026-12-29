<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Review\Model\Review\Config;
use Magento\Store\Model\StoreManagerInterface;

/** Only the authenticated transport supplies customer identity. Never trust an input field for scope. */
class Participation
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $stores,
        private readonly StorefrontProduct $products,
        private readonly Config $reviews,
        private readonly Questions $questions,
        private readonly Settings $settings,
        private readonly Family $family,
        private readonly \Magento\Customer\Api\CustomerRepositoryInterface $customers,
        private readonly \Magento\Customer\Model\Config\Share $sharing,
        private readonly Text $text,
        private readonly SubmissionLimit $limit,
        private readonly PurchaseEvidence $evidence,
        private readonly Invalidate $invalidate
    ) {
    }

    public function submit(int $productId, int $customerId, array $input): string
    {
        $this->products->get($productId);
        $storeId = (int)$this->stores->getStore()->getId();
        if ($customerId > 0 && $this->sharing->isWebsiteScope()
            && (int)$this->customers->getById($customerId)->getWebsiteId() !== (int)$this->stores->getStore()->getWebsiteId()
        ) {
            throw new LocalizedException(__('Sign in on the current website.'), null, 403);
        }
        $action = $input['action'] ?? 'ask';
        if ($customerId < 1 && ($action !== 'ask' || !$this->settings->allowGuests())) {
            throw new LocalizedException(__('Sign in to continue.'), null, 403);
        }
        foreach (['question', 'text', 'category', 'disclosure', 'company_website'] as $key) {
            if (isset($input[$key]) && !is_string($input[$key])) {
                throw new LocalizedException(__('Check your submission.'));
            }
        }
        if (($input['company_website'] ?? '') !== '') {
            throw new LocalizedException(__('Check your submission.'));
        }
        $this->limit->consume($storeId, $action === 'ask' ? 0 : $customerId);
        if ($action === 'ask') {
            $this->questions->submit(
                $productId,
                $storeId,
                $input['question'] ?? '',
                $customerId,
                $this->flag($input['is_private'] ?? false),
                $this->flag($input['notify'] ?? false)
            );
            return (string)__('Thank you. New questions go to the store for moderation.');
        }
        if (in_array($action, ['contribute', 'escalate'], true)) {
            $this->community($customerId, $productId, $storeId, $action, $input);
        } elseif ($this->reviews->isEnabled() && in_array($action, ['helpful', 'unhelpful', 'report', 'appeal'], true)) {
            $this->review($customerId, $productId, $storeId, $action, $input);
        } else {
            throw new LocalizedException(__('Choose an available action.'));
        }
        if ($this->family->variants($productId, $storeId)) {
            $this->invalidate->pages();
        } else {
            $this->invalidate->pages($productId, $storeId);
        }
        return (string)__('Thank you. Your feedback has been recorded.');
    }

    private function flag(mixed $value): bool
    {
        if (!in_array($value, [0, 1, '0', '1', false, true], true)) {
            throw new LocalizedException(__('Check the privacy and notification options.'));
        }
        return (bool)$value;
    }

    private function review(int $customerId, int $productId, int $storeId, string $action, array $input): void
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(...);
        $id = filter_var($input['review_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
        $report = $table('kramkit_review_report');
        if ($action === 'appeal') {
            $reportId = filter_var($input['report_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
            $id = (int)$db->fetchOne($db->select()->from($report, 'review_id')
                ->where('report_id = ?', $reportId)->where('customer_id = ?', $customerId)
                ->where('store_id = ?', $storeId));
        }
        $review = $db->fetchRow($db->select()->from(['r' => $table('review')], ['review_id'])
            ->join(['s' => $table('review_store')], 's.review_id = r.review_id', [])
            ->join(['e' => $table('review_entity')], 'r.entity_id = e.entity_id', [])
            ->join(['d' => $table('review_detail')], 'd.review_id = r.review_id', ['customer_id'])
            ->where('r.review_id = ?', $id)->where('r.entity_pk_value IN (?)', $this->family->ids($productId, $storeId, 0))
            ->where("e.entity_code = 'product' AND r.status_id = 1")->where('s.store_id = ?', $storeId));
        if (!$review) {
            throw new LocalizedException(__('This review is unavailable.'));
        }
        $keys = ['review_id' => $id, 'customer_id' => $customerId, 'store_id' => $storeId];
        if ($action === 'appeal') {
            $changed = $db->update($report, ['status' => 'appealed', 'appeal' => $this->text->answer($input['text'] ?? ''),
                'revision' => new \Magento\Framework\DB\Sql\Expression('revision + 1')], [
                'report_id = ?' => $reportId, 'customer_id = ?' => $customerId, 'store_id = ?' => $storeId,
                'status = ?' => 'dismissed', 'appeal IS NULL'
            ]);
            if (!$changed) {
                throw new LocalizedException(__('This report cannot be appealed.'));
            }
        } elseif ($action === 'report') {
            if (!in_array($input['category'] ?? '', ['spam','abuse','privacy','unrelated'], true)) {
                throw new LocalizedException(__('Select a reason for the report.'));
            }
            $db->insertOnDuplicate($report, $keys + ['category' => $input['category']], ['review_id']);
        } else {
            if ((int)$review['customer_id'] === $customerId) {
                throw new LocalizedException(__('You cannot vote on your own review.'));
            }
            $db->insertOnDuplicate($table('kramkit_review_vote'), $keys + [
                'helpful' => (int)($action === 'helpful')
            ], ['helpful']);
        }
    }

    private function community(int $customerId, int $productId, int $storeId, string $action, array $input): void
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(Questions::COMMUNITY);
        $query = $db->select()->from(['q' => $this->resource->getTableName(Questions::TABLE)], ['question_id'])
            ->where('q.product_id IN (?)', $this->family->ids($productId, $storeId, 0))->where('q.store_id = ?', $storeId)
            ->where("q.status = 'published' AND q.is_private = 0");
        if ($action === 'escalate') {
            $id = filter_var($input['contribution_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
            $query->join(['c' => $table], 'c.question_id = q.question_id', [])->where('c.contribution_id = ?', $id);
            if ($db->fetchOne($query)) {
                $db->update($table, [
                    'status' => 'escalated', 'revision' => new \Magento\Framework\DB\Sql\Expression('revision + 1')
                ], ['contribution_id = ?' => $id, 'status = ?' => 'published']);
                return;
            }
        } else {
            $id = filter_var($input['question_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
            $actual = (int)$db->fetchOne($query->reset('columns')->columns('q.product_id')->where('q.question_id = ?', $id));
            if ($actual && $this->evidence->purchased($customerId, $actual, $storeId)
            ) {
                $db->insertOnDuplicate($table, [
                    'customer_id' => $customerId,
                    'question_id' => $id,
                    'answer' => $this->text->answer($input['text'] ?? ''),
                    'disclosure' => $this->text->answer($input['disclosure'] ?? '')
                ], ['question_id']);
                return;
            }
        }
        throw new LocalizedException(__('Check the question and purchase eligibility.'));
    }
}
