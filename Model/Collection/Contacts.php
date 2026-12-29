<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Collection;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;

class Contacts
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly DeploymentConfig $deployment,
        private readonly LockManagerInterface $locks
    ) {
    }

    public function digest(string $email): string
    {
        $email = mb_strtolower(trim($email));
        if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new LocalizedException(__('A valid email address is required.'));
        }
        $keys = preg_split('/\s+/', trim((string)$this->deployment->get('crypt/key')), -1, PREG_SPLIT_NO_EMPTY);
        if (!$keys) {
            throw new LocalizedException(__('The Magento encryption key is unavailable.'));
        }
        return hash_hmac('sha256', "kramkit-review-contact\0" . $email, $keys[0]);
    }

    /**
     * Serialize delivery and preference changes for the same address on every website.
     */
    public function locked(string $recipient, callable $callback): mixed
    {
        $lock = 'kramkit_rv_contact_' . substr($recipient, 0, 28);
        if (!$this->locks->lock($lock, 5)) {
            throw new LocalizedException(__('This contact is busy. Try again in a moment.'));
        }
        try {
            return $callback();
        } finally {
            $this->locks->unlock($lock);
        }
    }

    public function blocked(string $recipient, ?int $invitationStore = null): ?string
    {
        $db = $this->resource->getConnection();
        $controls = $db->fetchRow($db->select()->from($this->resource->getTableName('kramkit_review_contact'))
            ->where('recipient = ?', $recipient));
        if (!empty($controls['suppressed'])) {
            return 'globally_suppressed';
        }
        if ($invitationStore === null) {
            return null;
        }
        if (!empty($controls['unsubscribed'])) {
            return 'unsubscribed';
        }

        $consent = $db->fetchOne($db->select()->from(
            $this->resource->getTableName('kramkit_review_contact_consent'),
            ['granted_at']
        )->where('recipient = ?', $recipient)->where('store_id = ?', $invitationStore));
        return $consent ? null : 'consent_missing';
    }

    public function consent(string $recipient, int $storeId, string $evidence): void
    {
        $evidence = trim($evidence);
        if ($evidence === '' || mb_strlen($evidence) > 120 || preg_match('/[\p{C}]/u', $evidence) !== 0) {
            throw new LocalizedException(__('Enter a consent record reference of 1 to 120 characters.'));
        }
        $this->locked($recipient, function () use ($recipient, $storeId, $evidence): void {
            $this->resource->getConnection()->insertOnDuplicate(
                $this->resource->getTableName('kramkit_review_contact_consent'),
                [
                    'recipient' => $recipient,
                    'store_id' => $storeId,
                    'evidence' => $evidence,
                    'granted_at' => Queue::utc(time()),
                ],
                ['evidence', 'granted_at']
            );
        });
    }

    public function withdraw(string $recipient, int $storeId): void
    {
        $this->locked($recipient, function () use ($recipient, $storeId): void {
            $this->resource->getConnection()->delete(
                $this->resource->getTableName('kramkit_review_contact_consent'),
                ['recipient = ?' => $recipient, 'store_id = ?' => $storeId]
            );
        });
    }

    public function suppress(string $recipient, bool $suppressed): void
    {
        $this->locked($recipient, fn () => $this->writeFlag($recipient, 'suppressed', $suppressed));
    }

    public function unsubscribe(string $recipient, bool $unsubscribed = true): void
    {
        $this->locked($recipient, fn () => $this->writeFlag($recipient, 'unsubscribed', $unsubscribed));
    }

    /** @return array<string, mixed> */
    public function export(string $recipient): array
    {
        $db = $this->resource->getConnection();
        return [
            'preferences' => $db->fetchRow($db->select()->from(
                $this->resource->getTableName('kramkit_review_contact'),
                ['suppressed', 'unsubscribed', 'updated_at']
            )->where('recipient = ?', $recipient)) ?: null,
            'consents' => $db->fetchAll($db->select()->from(
                $this->resource->getTableName('kramkit_review_contact_consent'),
                ['store_id', 'evidence', 'granted_at']
            )->where('recipient = ?', $recipient)),
        ];
    }

    /**
     * Called under the contact lock during erasure to keep subsequent traffic blocked.
     */
    public function retainSuppression(string $recipient): void
    {
        $this->resource->getConnection()->delete(
            $this->resource->getTableName('kramkit_review_contact_consent'),
            ['recipient = ?' => $recipient]
        );
        $this->writeFlag($recipient, 'suppressed', true);
        $this->writeFlag($recipient, 'unsubscribed', true);
    }

    private function writeFlag(string $recipient, string $field, bool $value): void
    {
        $this->resource->getConnection()->insertOnDuplicate(
            $this->resource->getTableName('kramkit_review_contact'),
            ['recipient' => $recipient, $field => (int)$value, 'updated_at' => Queue::utc(time())],
            [$field, 'updated_at']
        );
    }
}
