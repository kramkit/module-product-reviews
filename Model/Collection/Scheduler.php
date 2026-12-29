<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Collection;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\FlagManager;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Scheduler
{
    private const SCAN_FLAG = 'kramkit_review_order_scan';

    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly CustomerRepositoryInterface $customers,
        private readonly FlagManager $flags,
        private readonly LockManagerInterface $locks,
        private readonly Contacts $contacts,
        private readonly Orders $orders,
        private readonly Policy $policy,
        private readonly Queue $queue,
        private readonly Notifications $notifications,
        private readonly Mailer $mailer,
        private readonly LoggerInterface $logger
    ) {
    }

    /** Process one bounded scheduling batch. */
    public function execute(): void
    {
        if (!$this->locks->lock('kramkit_review_collection', 0)) {
            return;
        }
        try {
            $now = time();
            $storeIds = [];
            foreach ($this->stores->getStores() as $store) {
                $storeId = (int)$store->getId();
                $settings = $this->policy->forStore($storeId);
                if ($store->isActive() && $settings['transport'] !== 'off' && $settings['audience'] !== 'none') {
                    $storeIds[] = $storeId;
                }
                $this->prune($storeId, $settings, $now);
            }
            $this->scan($storeIds, $now);
            foreach ($this->queue->stale($now) as $jobId) {
                $this->queue->change((int)$jobId, ['status' => 'uncertain'], 'interrupted_handoff', $now, [
                    'status = ?' => 'sending',
                ]);
            }
            foreach ($this->queue->due($now) as $job) {
                $this->process($job);
            }
        } finally {
            $this->locks->unlock('kramkit_review_collection');
        }
    }

    /** @return array<string, mixed> */
    public function preview(int $orderId, int $now): array
    {
        $order = $this->orders->find($orderId);
        if ($order === null || !(int)$order['store_id']) {
            return ['order_id' => $orderId, 'reason' => 'order_unavailable'];
        }
        $settings = $this->policy->forStore((int)$order['store_id']);
        $result = $this->orders->evaluate($order, $settings, $now);
        if (isset($result['recipient']) && !$this->orderAddressMatches($order, $result['recipient'])) {
            $result['reason'] = 'account_contact_changed';
        }
        unset($result['recipient']);
        $existing = $this->queue->source('invitation', $orderId, $settings['campaign']);
        return $result + [
            'order_id' => $orderId,
            'store_id' => (int)$order['store_id'],
            'campaign' => $settings['campaign'],
            'scheduled_job' => $existing ? $this->queue->history((int)$existing['job_id']) : null,
        ];
    }

    /** @param int[] $storeIds */
    private function scan(array $storeIds, int $now): void
    {
        if (!$storeIds) {
            return;
        }
        $after = (int)$this->flags->getFlagData(self::SCAN_FLAG);
        $candidates = $this->orders->candidates($after, $now, $storeIds);
        foreach ($candidates as $order) {
            $storeId = (int)$order['store_id'];
            $after = (int)$order['entity_id'];
            try {
                $settings = $this->policy->forStore($storeId);
                if ($this->queue->source('invitation', $after, $settings['campaign']) !== null) {
                    continue;
                }
                $result = $this->orders->evaluate($order, $settings, $now);
                if (!in_array($result['reason'], ['ready', 'delivery_window', 'contact_cap'], true)
                    || !$this->orderAddressMatches($order, $result['recipient'])
                    || $result['due_at'] > Queue::timestamp($order['created_at']) + $settings['lookback_days'] * 86400
                ) {
                    continue;
                }
                $this->contacts->locked($result['recipient'], function () use ($storeId, $after, $settings, $result, $now): void {
                    if ($this->contacts->blocked($result['recipient'], $storeId) === null) {
                        $this->queue->add([
                            'kind' => 'invitation',
                            'source_id' => $after,
                            'store_id' => $storeId,
                            'campaign' => $settings['campaign'],
                            'recipient' => $result['recipient'],
                        ], $now, $result['due_at']);
                    }
                });
            } catch (\Throwable $exception) {
                $this->logger->warning('Review invitation eligibility check failed.', ['type' => $exception::class]);
            }
        }
        $this->flags->saveFlag(self::SCAN_FLAG, count($candidates) < 150 ? 0 : $after);
    }

    /** @param array<string, mixed> $due */
    private function process(array $due): void
    {
        $id = (int)$due['job_id'];
        try {
            $this->contacts->locked($due['recipient'], function () use ($id): void {
                $now = time();
                $job = $this->queue->find($id);
                if ($job === null || !in_array($job['status'], ['queued', 'retry'], true)) {
                    return;
                }
                $settings = $this->policy->forStore((int)$job['store_id']);
                $current = $this->current($job, $settings, $now);
                if ($this->defer($job, $current, $now)) {
                    return;
                }
                $attempt = (int)$job['attempts'] + 1;
                $isInvitation = $job['kind'] === 'invitation';
                $token = $isInvitation ? bin2hex(random_bytes(32)) : '';
                $terms = $isInvitation ? $settings['incentive_disclosure'] : '';
                try {
                    $send = $this->mailer->prepare($job, $current['email'], $settings['transport'], $token, $terms);
                } catch (\Throwable $exception) {
                    $this->logger->warning('Review mail preparation failed.', ['type' => $exception::class]);
                    $this->queue->change($id, [
                        'status' => $attempt < 3 ? 'retry' : 'failed',
                        'attempts' => $attempt,
                        'due_at' => Queue::utc($now + $attempt * 300),
                    ], 'preparation_failed', $now);
                    return;
                }
                $now = time();
                $checked = $this->current($job, $settings, $now);
                if ($this->defer($job, $checked, $now)) {
                    return;
                }

                $data = ['status' => 'sending', 'attempts' => $attempt, 'handoff_at' => Queue::utc($now)];
                if ($isInvitation) {
                    $data += [
                        'token_hash' => hash('sha256', $token),
                        'expires_at' => Queue::utc($now + $settings['expiry_days'] * 86400),
                        'items' => json_encode(array_keys($checked['items']), JSON_THROW_ON_ERROR),
                        'incentive_disclosure' => $terms === '' ? null : $terms,
                    ];
                }
                if (!$this->queue->change($id, $data, 'handoff_started', $now, ['status = ?' => $job['status']])) {
                    return;
                }

                try {
                    $send();
                } catch (\Throwable $exception) {
                    $this->logger->warning('Review mail handoff returned an uncertain outcome.', ['type' => $exception::class]);
                    $this->queue->change($id, ['status' => 'uncertain'], 'handoff_uncertain', $now);
                    return;
                }
                $this->queue->change($id, ['status' => 'sent'], 'sent', $now);
            });
        } catch (\Throwable $exception) {
            $this->logger->warning('Review mail job could not run.', ['job_id' => $id, 'type' => $exception::class]);
        }
    }

    /**
     * @param array<string, mixed> $job
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private function current(array $job, array $settings, int $now): array
    {
        if ($settings['transport'] === 'off') {
            return ['reason' => 'transport_off', 'due_at' => $now + 3600];
        }
        if ($job['kind'] === 'answer') {
            $current = $this->notifications->current((int)$job['source_id'], (int)$job['campaign']);
            if ($current['reason'] === 'ready' && !hash_equals($job['recipient'], $current['recipient'])) {
                return ['reason' => 'account_contact_changed'];
            }
            return $current;
        }
        if ($job['campaign'] !== $settings['campaign']) {
            return ['reason' => 'campaign_changed'];
        }
        $order = $this->orders->find((int)$job['source_id']);
        if ($order === null || (int)$order['store_id'] !== (int)$job['store_id']) {
            return ['reason' => 'order_unavailable'];
        }
        $current = $this->orders->evaluate($order, $settings, $now);
        if (isset($current['recipient']) && (!hash_equals($job['recipient'], $current['recipient'])
            || !$this->orderAddressMatches($order, $job['recipient']))
        ) {
            return ['reason' => 'account_contact_changed'];
        }
        return $current + ['email' => (string)$order['customer_email']];
    }

    /**
     * @param array<string, mixed> $job
     * @param array<string, mixed> $decision
     */
    private function defer(array $job, array $decision, int $now): bool
    {
        $reason = $decision['reason'];
        if ($reason === 'ready') {
            return false;
        }
        $delay = match ($reason) {
            'contact_cap', 'delivery_window', 'transport_off' => max(60, ($decision['due_at'] ?? $now) - $now),
            'awaiting_fulfillment' => 3600,
            default => null,
        };
        if ($delay !== null && Queue::timestamp($job['created_at']) + 180 * 86400 < $now) {
            $delay = null;
            $reason = 'job_too_old';
        }
        $data = $delay === null
            ? ['status' => 'skipped']
            : ['due_at' => Queue::utc($now + $delay)];
        $this->queue->change((int)$job['job_id'], $data, $reason, $now);
        return true;
    }

    /** @param array<string, mixed> $order */
    private function orderAddressMatches(array $order, string $recipient): bool
    {
        if (!empty($order['customer_is_guest']) || !(int)$order['customer_id']) {
            return true;
        }
        try {
            return hash_equals($recipient, $this->contacts->digest(
                $this->customers->getById((int)$order['customer_id'])->getEmail()
            ));
        } catch (LocalizedException) {
            return false;
        }
    }

    /** @param array<string, mixed> $settings */
    private function prune(int $storeId, array $settings, int $now): void
    {
        $days = max($settings['retention_days'], $settings['lookback_days'], $settings['cap_days']);
        $this->queue->prune($storeId, $now - $days * 86400, $this->mailer->removeSinkRecords(...));
    }
}
