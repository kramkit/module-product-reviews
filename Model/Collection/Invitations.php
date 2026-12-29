<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Collection;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

class Invitations
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Contacts $contacts,
        private readonly Orders $orders,
        private readonly Policy $policy,
        private readonly Queue $queue,
        private readonly ReviewSubmission $reviews
    ) {
    }

    public static function validToken(mixed $token): bool
    {
        return is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token) === 1;
    }

    /** @return array<string, mixed> */
    public function view(string $token, int $storeId, int $customerId, int $now): array
    {
        return $this->offered($this->find($token, $storeId), $storeId, $customerId, $now);
    }

    /** @return int[] */
    public function submit(string $token, int $storeId, int $customerId, int $jobId, mixed $data, int $now): array
    {
        $initial = $this->find($token, $storeId);
        if ((int)$initial['job_id'] !== $jobId) {
            throw new LocalizedException(__('Reload the invitation before submitting.'));
        }

        return $this->contacts->locked($initial['recipient'], function () use ($token, $storeId, $customerId, $data, $now): array {
            $db = $this->resource->getConnection();
            $db->beginTransaction();
            try {
                $job = $this->find($token, $storeId, true);
                $set = $this->offered($job, $storeId, $customerId, $now);
                if ($set['status'] !== 'ready') {
                    throw new LocalizedException(__('This invitation is unavailable.'));
                }
                $validated = $this->reviews->validate($set['items'], $data, $storeId);
                $reviewIds = [];
                foreach ($validated as $itemId => $review) {
                    $reviewIds[] = $this->reviews->save(
                        $review,
                        $itemId,
                        $storeId,
                        $set['customer_id'],
                        $job['incentive_disclosure']
                    );
                }
                $this->queue->change((int)$job['job_id'], ['consumed_at' => Queue::utc($now)], 'redeemed', $now);
                $db->commit();
                return $reviewIds;
            } catch (\Throwable $exception) {
                $db->rollBack();
                throw $exception;
            }
        });
    }

    public function identify(string $token, int $storeId): int
    {
        return (int)$this->find($token, $storeId)['job_id'];
    }

    public function unsubscribe(string $token, int $storeId, int $jobId): void
    {
        $job = $this->find($token, $storeId);
        if ((int)$job['job_id'] !== $jobId) {
            throw new LocalizedException(__('Reload the invitation before changing your preferences.'));
        }
        $this->contacts->unsubscribe($job['recipient']);
    }

    /** @return array<string, mixed> */
    private function find(string $token, int $storeId, bool $lock = false): array
    {
        $job = self::validToken($token) ? $this->queue->token($token, $lock) : null;
        if ($job === null || (int)$job['store_id'] !== $storeId) {
            throw new LocalizedException(__('This invitation is unavailable.'));
        }
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function offered(array $job, int $storeId, int $customerId, int $now): array
    {
        if ($job['consumed_at']) {
            return ['status' => 'used'];
        }
        if (!in_array($job['status'], ['sent', 'uncertain', 'sending'], true)
            || empty($job['expires_at']) || Queue::timestamp($job['expires_at']) <= $now
        ) {
            throw new LocalizedException(__('This invitation is unavailable.'));
        }

        $order = $this->orders->find((int)$job['source_id']);
        if ($order === null || (int)$order['store_id'] !== $storeId) {
            throw new LocalizedException(__('This invitation is unavailable.'));
        }
        $owner = $order['customer_is_guest'] ? null : (int)$order['customer_id'];
        if ($owner !== null && (!$owner || $owner !== $customerId)) {
            return ['status' => 'sign_in'];
        }

        $offered = json_decode($job['items'], true, 8, JSON_THROW_ON_ERROR);
        $current = $this->orders->evaluate($order, $this->policy->forStore($storeId), $now, $offered);
        if ($current['reason'] !== 'ready' || !hash_equals($job['recipient'], $current['recipient'])) {
            throw new LocalizedException(__('No products are available to review from this invitation.'));
        }
        return [
            'status' => 'ready',
            'customer_id' => $owner,
            'job_id' => (int)$job['job_id'],
            'items' => $current['items'],
            'incentive_disclosure' => $job['incentive_disclosure'],
            'ratings' => $this->reviews->ratings($storeId),
        ];
    }
}
