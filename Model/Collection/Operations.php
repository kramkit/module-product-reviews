<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Collection;

use KramKit\ProductReviews\Model\Migration\NativeReview;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

class Operations
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Contacts $contacts,
        private readonly Queue $queue,
        private readonly Mailer $mailer,
        private readonly NativeReview $nativeReview
    ) {
    }

    public function revoke(int $jobId): void
    {
        $job = $this->requiredJob($jobId);
        $this->contacts->locked($job['recipient'], function () use ($jobId): void {
            $this->requiredJob($jobId);
            $this->queue->change($jobId, ['status' => 'revoked'], 'revoked', time());
        });
    }

    public function retry(int $jobId, bool $confirmedUndelivered): void
    {
        $job = $this->requiredJob($jobId);
        $this->contacts->locked($job['recipient'], function () use ($jobId, $confirmedUndelivered): void {
            $current = $this->requiredJob($jobId);
            if ($current['consumed_at'] || !in_array($current['status'], ['failed', 'uncertain'], true)) {
                throw new LocalizedException(__('This mail job cannot be retried.'));
            }
            if ($current['status'] === 'uncertain' && !$confirmedUndelivered) {
                throw new LocalizedException(__('Verify the transport did not deliver this message before retrying.'));
            }
            $now = time();
            $this->queue->change($jobId, [
                'status' => 'retry',
                'due_at' => Queue::utc($now),
                'handoff_at' => null,
                'token_hash' => null,
                'expires_at' => null,
                'items' => null,
                'incentive_disclosure' => null,
            ], 'retry_authorized', $now);
        });
    }

    /** @return array<string, mixed> */
    public function export(string $email): array
    {
        $recipient = $this->contacts->digest($email);
        return $this->contacts->locked($recipient, function () use ($recipient, $email): array {
            return $this->contacts->export($recipient) + [
                'delivery_history' => $this->queue->export($recipient),
                'invitation_reviews' => $this->invitationReviews($recipient, $email),
            ];
        });
    }

    /** @return array<string, int> */
    public function erase(string $email): array
    {
        $recipient = $this->contacts->digest($email);
        return $this->contacts->locked($recipient, function () use ($recipient, $email): array {
            $db = $this->resource->getConnection();
            $db->beginTransaction();
            try {
                $this->contacts->retainSuppression($recipient);
                $products = [];
                foreach ($this->invitationReviews($recipient, $email) as $row) {
                    $id = (string)$row['review_id'];
                    $snapshot = $this->nativeReview->snapshot($id, true);
                    if ($snapshot['review']) {
                        $products[] = $this->nativeReview->delete($id, $snapshot);
                    }
                }
                $jobIds = $db->fetchCol($db->select()->from($this->queue->table(), ['job_id'])
                    ->where('recipient = ?', $recipient)->forUpdate());
                $this->mailer->removeSinkRecords(array_map('intval', $jobIds));
                $jobs = $db->delete($this->queue->table(), ['recipient = ?' => $recipient]);
                $db->commit();
            } catch (\Throwable $exception) {
                $db->rollBack();
                throw $exception;
            }
            foreach (array_unique($products) as $productId) {
                $this->nativeReview->refresh($productId);
            }
            return ['deleted_reviews' => count($products), 'deleted_mail_jobs' => $jobs];
        });
    }

    /** @return array<string, mixed> */
    private function requiredJob(int $jobId): array
    {
        $job = $this->queue->find($jobId);
        if ($job === null) {
            throw new LocalizedException(__('Mail job %1 was not found.', $jobId));
        }
        return $job;
    }

    /** @return array<int, array<string, mixed>> */
    private function invitationReviews(string $recipient, string $email): array
    {
        $db = $this->resource->getConnection();
        $sourceIds = $db->select()->from($this->queue->table(), ['source_id'])
            ->where('recipient = ?', $recipient)->where('kind = ?', 'invitation')->where('consumed_at IS NOT NULL');
        $proof = $this->resource->getTableName('kramkit_review_invitation_proof');
        $emailMatch = $db->quoteInto('LOWER(TRIM(purchase.customer_email)) = ?', mb_strtolower(trim($email)));
        return $db->fetchAll($db->select()
            ->from(['proof' => $proof], ['review_id', 'store_id', 'incentive_disclosure'])
            ->joinInner(
                ['detail' => $this->resource->getTableName('review_detail')],
                'detail.review_id = proof.review_id',
                ['nickname', 'title', 'detail']
            )
            ->joinInner(
                ['review' => $this->resource->getTableName('review')],
                'review.review_id = proof.review_id',
                ['entity_pk_value', 'status_id', 'created_at']
            )
            ->joinInner(
                ['item' => $this->resource->getTableName('sales_order_item')],
                'item.item_id = proof.order_item_id',
                []
            )
            ->joinInner(
                ['purchase' => $this->resource->getTableName('sales_order')],
                'purchase.entity_id = item.order_id',
                []
            )
            ->where($emailMatch . ' OR purchase.entity_id IN (' . $sourceIds . ')')
            ->order('proof.review_id ASC'));
    }
}
