<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model;

use Magento\Backend\Model\Auth\Session;
use Magento\Store\Model\StoreManagerInterface;

/** Restrict both reads and decisions to the administrator's store roles. */
class StoreAccess
{
    public function __construct(
        private readonly Session $session,
        private readonly StoreManagerInterface $stores,
        private readonly Settings $settings
    ) {
    }

    public function allowed(int $storeId): bool
    {
        $user = $this->session->getUser();
        if (!$user || !$user->getId() || $storeId < 1 || !isset($this->stores->getStores()[$storeId])) {
            return false;
        }
        $roles = trim((string)$this->settings->value('role_ids', $storeId));
        return $roles === '' || in_array((string)$user->getRole()->getId(), array_map('trim', explode(',', $roles)), true);
    }

    public function roleId(): int
    {
        return (int)$this->session->getUser()?->getRole()?->getId();
    }

    public function ids(): array
    {
        return array_values(array_filter(array_keys($this->stores->getStores()), $this->allowed(...)));
    }
}
