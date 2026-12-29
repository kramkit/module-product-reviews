<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Integration;

use InvalidArgumentException;
use KramKit\ProductReviews\Model\Settings;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Authorization\Policy\Acl;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\User\Model\UserFactory;

class Policy
{
    private const PREFIX = 'kramkit_reviews/integrations/';
    private const CHANNELS = ['syndication', 'certification', 'translation'];

    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly ResourceConnection $resource,
        private readonly ScopeConfigInterface $config,
        private readonly UserFactory $users,
        private readonly Acl $acl,
        private readonly Settings $settings
    ) {
    }

    public function store(string $code): StoreInterface
    {
        $stores = $this->stores->getStores(false, true);
        if ($code === '' || !isset($stores[$code])) {
            throw new InvalidArgumentException('Choose an existing storefront store view code.');
        }
        $store = $stores[$code];
        if ((int)$store->getId() < 1 || !$store->getIsActive()) {
            throw new InvalidArgumentException('Choose an active storefront store view.');
        }
        return $store;
    }

    public function assertOptIn(StoreInterface $store, string $channel, string $provider): void
    {
        self::provider($provider);
        if (!in_array($channel, self::CHANNELS, true)) {
            throw new InvalidArgumentException('Choose a supported integration.');
        }

        // An explicit store record is required so an inherited website setting cannot authorize a transfer.
        $path = self::PREFIX . $channel . '_providers';
        $db = $this->resource->getConnection();
        $value = (string)$db->fetchOne($db->select()
            ->from($this->resource->getTableName('core_config_data'), ['value'])
            ->where('scope = ?', 'stores')
            ->where('scope_id = ?', (int)$store->getId())
            ->where('path = ?', $path));
        $effective = (string)$this->config->getValue($path, ScopeInterface::SCOPE_STORE, $store->getCode());
        if (!$this->includes($value, $provider) || !$this->includes($effective, $provider)) {
            throw new InvalidArgumentException('This provider is not enabled for the integration in the selected store view.');
        }
    }

    private function includes(string $value, string $provider): bool
    {
        return in_array($provider, array_map('trim', preg_split('/\R/u', $value) ?: []), true);
    }

    public function assertApprover(int $actorId, StoreInterface $store): void
    {
        $admin = $this->users->create()->load($actorId);
        $role = $admin->getId() ? (string)$admin->getRole()->getId() : '';
        $allowed = trim((string)$this->settings->value('role_ids', (int)$store->getId()));
        if (!$admin->getIsActive() || $role === '' || !$this->acl->isAllowed($role, 'KramKit_ProductReviews::publish')
            || ($allowed !== '' && !in_array($role, array_map('trim', explode(',', $allowed)), true))
        ) {
            throw new InvalidArgumentException('Choose an active review publisher with access to this store view.');
        }
    }

    public static function provider(string $provider): void
    {
        if (!preg_match('/\A[a-z][a-z0-9_-]{1,39}\z/D', $provider)) {
            throw new InvalidArgumentException('Provide a provider ID with 2 to 40 lowercase letters, digits, hyphens or underscores.');
        }
    }

    public static function reviewId(mixed $id): string
    {
        if (!is_string($id) || !preg_match('/\A[1-9][0-9]{0,19}\z/D', $id)
            || (strlen($id) === 20 && strcmp($id, '18446744073709551615') > 0)
        ) {
            throw new InvalidArgumentException('Provide a valid positive review ID.');
        }
        return $id;
    }
}
