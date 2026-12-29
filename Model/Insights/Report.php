<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Insights;

use KramKit\ProductReviews\Model\StoreAccess;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;

class Report
{
    public const MINIMUM = 5;
    private const PAGE_SIZE = 25;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreAccess $access,
        private readonly Activity $activity
    ) {
    }

    public function page(int $storeId, string $sku, int $page): array
    {
        if (!$this->access->allowed($storeId)) {
            return ['items' => [], 'next' => false];
        }
        $db = $this->resource->getConnection();
        $catalog = $this->resource->getTableName('catalog_product_entity');
        // Read only indexed fields until each product and topic has a single qualifying row.
        $groups = $db->select()->from(['e' => $this->resource->getTableName(Activity::TABLE)], [
            'product_id', 'topic_key',
            'searches' => new Expression('COUNT(*)'),
            'choices' => new Expression('SUM(e.selected)'),
            'empty_count' => new Expression('SUM(e.no_match)'),
            'openings' => new Expression('SUM(e.asked)'),
        ])->where('e.store_id = ?', $storeId)
            ->where('e.search_day >= ?', Purge::firstDay())
            ->group(['e.product_id', 'e.topic_key'])
            ->having('COUNT(*) >= ?', self::MINIMUM);
        if ($sku !== '') {
            $product = $db->select()->from($catalog, 'entity_id')->where('sku = ?', $sku);
            $groups->where('e.product_id IN (?)', $product);
        }
        $query = $db->select()->from(['g' => $groups], [
            'topic_key', 'searches', 'choices', 'empty_count', 'openings'
        ])->join(['p' => $catalog], 'p.entity_id = g.product_id', ['sku'])
            ->order(['g.empty_count DESC', 'g.openings DESC', 'g.searches DESC', 'p.sku ASC', 'g.topic_key ASC'])
            ->limit(self::PAGE_SIZE + 1, (min(100000, max(1, $page)) - 1) * self::PAGE_SIZE);
        $items = $db->fetchAll($query);
        $more = count($items) > self::PAGE_SIZE;
        if ($more) {
            array_pop($items);
        }
        $labels = $this->activity->labels($storeId);
        foreach ($items as &$item) {
            $key = $item['topic_key'];
            $item['topic'] = $key === Activity::OTHER ? __('Other searches') : ($labels[$key] ?? __('Retired topic'));
            unset($item['topic_key']);
        }
        return ['items' => $items, 'next' => $more];
    }
}
