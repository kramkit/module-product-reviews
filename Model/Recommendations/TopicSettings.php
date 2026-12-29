<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Recommendations;

use Magento\Config\Model\Config\Reader\Source\Deployed\SettingChecker;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\ManagerInterface;
use Magento\Review\Model\Review\Config as ReviewConfig;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class TopicSettings
{
    public const TOPICS = 'kramkit_reviews/general/topics';
    public const ENABLED = 'kramkit_reviews/general/enabled';
    public const ROLES = 'kramkit_reviews/general/role_ids';
    public const LOCALE = 'general/locale/code';
    private const PATHS = [self::TOPICS, self::ENABLED, self::ROLES, self::LOCALE, ReviewConfig::XML_PATH_REVIEW_ACTIVE];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $stores,
        private readonly ScopeConfigInterface $config,
        private readonly SettingChecker $checker,
        private readonly ReinitableConfigInterface $reinitable,
        private readonly ManagerInterface $events
    ) {
    }

    /**
     * Read the current DB values so a concurrent Admin configuration save cannot be missed by a warm config cache.
     * Lock using the same scope/path keys that the Magento configuration editor uses.
     */
    public function read(StoreInterface $store, bool $lock): array
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('core_config_data');
        $websiteId = (int)$store->getWebsiteId();
        $website = (string)$this->stores->getWebsite($websiteId)->getCode();
        $levels = [
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT => [0, null],
            ScopeInterface::SCOPE_WEBSITES => [$websiteId, $website],
            ScopeInterface::SCOPE_STORES => [(int)$store->getId(), (string)$store->getCode()],
        ];
        $rows = [];
        $deployed = [];
        foreach ($levels as $scope => [$id, $code]) {
            $query = $db->select()->from($table, ['path', 'config_id', 'value', 'updated_at'])
                ->where('scope = ?', $scope)->where('scope_id = ?', $id)->where('path IN (?)', self::PATHS)
                ->order('path ASC')->forUpdate($lock);
            $rows[$scope] = $db->fetchAssoc($query);
            foreach (self::PATHS as $path) {
                $deployed[$path] = ($deployed[$path] ?? false) || $this->checker->isReadOnly($path, $scope, $code);
            }
        }

        $values = [];
        foreach (self::PATHS as $path) {
            $values[$path] = !$deployed[$path] ? $this->nearestValue($rows, $path) : null;
            $values[$path] ??= $this->config->getValue($path, ScopeInterface::SCOPE_STORE, (int)$store->getId());
        }
        return [
            'values' => $values,
            'rows' => $rows,
            'locked' => $deployed[self::TOPICS],
            'overridden' => isset($rows[ScopeInterface::SCOPE_STORES][self::TOPICS]),
        ];
    }

    private function nearestValue(array $rows, string $path): mixed
    {
        return $rows[ScopeInterface::SCOPE_STORES][$path]['value']
            ?? $rows[ScopeInterface::SCOPE_WEBSITES][$path]['value']
            ?? $rows[ScopeConfigInterface::SCOPE_TYPE_DEFAULT][$path]['value']
            ?? null;
    }

    public function write(int $storeId, bool $overridden, string $value): void
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('core_config_data');
        $identity = ['scope' => ScopeInterface::SCOPE_STORES, 'scope_id' => $storeId, 'path' => self::TOPICS];
        if ($overridden) {
            $db->update($table, ['value' => $value], [
                'scope = ?' => $identity['scope'], 'scope_id = ?' => $storeId, 'path = ?' => self::TOPICS,
            ]);
            return;
        }
        // A concurrent first override must raise a duplicate key error instead of silently replacing it.
        $db->insert($table, $identity + ['value' => $value]);
    }

    public function refresh(StoreInterface $store): void
    {
        $this->reinitable->reinit();
        $this->events->dispatch('admin_system_config_changed_section_kramkit_reviews', [
            'website' => $this->stores->getWebsite($store->getWebsiteId())->getCode(),
            'store' => $store->getCode(),
            'changed_paths' => [self::TOPICS],
        ]);
    }
}
