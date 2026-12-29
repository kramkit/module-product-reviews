<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Collection;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

class Notifications
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly CustomerRepositoryInterface $customers,
        private readonly StoreManagerInterface $stores,
        private readonly Contacts $contacts,
        private readonly Policy $policy,
        private readonly Queue $queue
    ) {
    }

    public function queue(int $questionId, int $revision): void
    {
        $message = $this->current($questionId, $revision);
        if ($message['reason'] !== 'ready') {
            return;
        }
        $now = time();
        $this->contacts->locked($message['recipient'], function () use ($message, $questionId, $revision, $now): void {
            if ($this->contacts->blocked($message['recipient']) === null) {
                $this->queue->add([
                    'kind' => 'answer',
                    'source_id' => $questionId,
                    'campaign' => (string)$revision,
                    'store_id' => $message['store_id'],
                    'recipient' => $message['recipient'],
                ], $now, $now);
            }
        });
    }

    /** @return array<string, mixed> */
    public function current(int $questionId, int $revision): array
    {
        $db = $this->resource->getConnection();
        $row = $db->fetchRow($db->select()->from($this->resource->getTableName('kramkit_product_question'), [
            'customer_id', 'store_id', 'notify', 'status', 'revision', 'answer',
        ])->where('question_id = ?', $questionId));
        if (!$row || (int)$row['revision'] !== $revision || $row['status'] !== 'published' || trim((string)$row['answer']) === '') {
            return ['reason' => 'answer_changed'];
        }
        if (!(int)$row['customer_id'] || empty($row['notify'])) {
            return ['reason' => 'answer_opt_in_missing'];
        }
        $storeId = (int)$row['store_id'];
        $store = $this->stores->getStore($storeId);
        $settings = $this->policy->forStore($storeId);
        if (!$settings['answer_notifications'] || !$storeId || !$store->isActive()) {
            return ['reason' => 'answer_notifications_off'];
        }
        if ($settings['transport'] === 'off') {
            return ['reason' => 'transport_off'];
        }
        try {
            $email = $this->customers->getById((int)$row['customer_id'])->getEmail();
            $recipient = $this->contacts->digest($email);
        } catch (LocalizedException) {
            return ['reason' => 'invalid_contact'];
        }
        return [
            'reason' => $this->contacts->blocked($recipient) ?? 'ready',
            'email' => $email,
            'store_id' => $storeId,
            'recipient' => $recipient,
        ];
    }
}
