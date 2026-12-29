<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Support;

use KramKit\ProductReviews\Model\Questions;
use KramKit\ProductReviews\Model\StoreAccess;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DB\Sql\Expression;

class Report
{
    public const ADMIN_RESOURCE = 'KramKit_ProductReviews::support';

    private const COUNTERS = [
        'open', 'overdue', 'unassigned', 'reopened', 'first_replies', 'measured', 'on_time',
        'elapsed_seconds', 'business_seconds', 'answered', 'declined'
    ];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreAccess $access,
        private readonly AuthorizationInterface $authorization,
        private readonly Teams $teams,
        private readonly Policy $policy
    ) {
    }

    public function read(int $storeId, int $days, string $sku, string $audience): array
    {
        if (!$this->authorization->isAllowed(self::ADMIN_RESOURCE) || !$this->access->allowed($storeId)
            || !in_array($days, [7, 30, 90], true) || !in_array($audience, ['all', 'public', 'private'], true)
        ) {
            return [];
        }

        $now = time();
        $from = gmdate('Y-m-d', $now - ($days - 1) * 86400);
        $through = gmdate('Y-m-d H:i:s', $now);
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(...);
        $base = $db->select()->from(['q' => $table(Questions::TABLE)], []);
        if ($sku !== '') {
            $products = $db->select()->from($table('catalog_product_entity'), 'entity_id')->where('sku = ?', $sku);
            $base->where('q.product_id IN (?)', $products);
        }
        if ($audience !== 'all') {
            $base->where('q.is_private = ?', (int)($audience === 'private'));
        }

        // Keep the three time axes independent. Each aggregate can use its own index.
        $policy = $this->policy->forStore($storeId);
        $deadline = $db->quote($this->policy->cutoff($policy, $now));
        $active = (clone $base)->where('q.store_id = ?', $storeId);
        // The half-open interval contains exactly one integer store ID. It keeps MySQL on a
        // store/date range instead of scanning every question for the store via the SKU key.
        $window = $sku === ''
            ? $base->where('q.store_id >= ?', $storeId)->where('q.store_id < ?', $storeId + 1)
            : clone $active;
        $open = $active->where('q.status = ?', 'pending')->group('q.team_code')->columns([
            'team' => 'team_code',
            'open' => new Expression('COUNT(*)'),
            'overdue' => new Expression("SUM(COALESCE(q.waiting_since, q.created_at) <= $deadline)"),
            'unassigned' => new Expression('SUM(q.assigned_to IS NULL)'),
            'reopened' => new Expression('COUNT(q.waiting_since)'),
            'oldest' => new Expression('MIN(COALESCE(q.waiting_since, q.created_at))')
        ]);
        $replies = (clone $window)->where('q.first_answered_at >= ?', $from)
            ->where('q.first_answered_at <= ?', $through)->where('q.status <> ?', 'erased')
            ->group('q.first_team_code')->columns([
                'team' => 'first_team_code',
                'first_replies' => new Expression('COUNT(*)'),
                'measured' => new Expression('COUNT(q.first_business_seconds)'),
                'on_time' => new Expression('SUM(q.first_business_seconds <= q.first_target_seconds)'),
                'elapsed_seconds' => new Expression(
                    'SUM(GREATEST(0, TIMESTAMPDIFF(SECOND, q.created_at, q.first_answered_at)))'
                ),
                'business_seconds' => new Expression('SUM(q.first_business_seconds)')
            ]);
        $closed = (clone $window)->where('q.resolved_at >= ?', $from)->where('q.resolved_at <= ?', $through)
            ->where('q.status IN (?)', ['published', 'declined'])->group('q.team_code')->columns([
                'team' => 'team_code',
                'answered' => new Expression("SUM(q.status = 'published')"),
                'declined' => new Expression("SUM(q.status = 'declined')")
            ]);
        $items = [];
        foreach ([$open, $replies, $closed] as $query) {
            foreach ($db->fetchAll($query) as $group) {
                $code = (string)$group['team'];
                $items[$code] = $group + ($items[$code] ?? []);
            }
        }
        $teams = $this->teams->get($storeId);
        $totals = array_fill_keys(self::COUNTERS, 0) + ['oldest' => null];
        ksort($items);
        foreach ($items as $code => $row) {
            $label = $code === '' ? __('No team') : ($teams[$code]['label'] ?? __('Retired team (%1)', $code));
            foreach (self::COUNTERS as $key) {
                $row[$key] = (int)($row[$key] ?? 0);
                $totals[$key] += $row[$key];
            }
            if (isset($row['oldest']) && ($totals['oldest'] === null || $row['oldest'] < $totals['oldest'])) {
                $totals['oldest'] = $row['oldest'];
            }
            $items[$code] = $this->format($row, (string)$label, $code !== '' && !isset($teams[$code]));
        }
        return [
            'from' => $from, 'to' => gmdate('Y-m-d', $now), 'invalid_calendar' => $policy['invalid'],
            'items' => array_values($items), 'totals' => $this->format($totals, (string)__('Total'), false)
        ];
    }

    private function format(array $row, string $label, bool $retired): array
    {
        $row['team'] = (string)($row['team'] ?? '');
        $row['average_seconds'] = $row['first_replies']
            ? (int)round($row['elapsed_seconds'] / $row['first_replies']) : null;
        $row['average_business_seconds'] = $row['measured']
            ? (int)round($row['business_seconds'] / $row['measured']) : null;
        unset($row['business_seconds'], $row['elapsed_seconds']);
        return $row + ['label' => $label, 'oldest' => null, 'retired' => $retired];
    }
}
