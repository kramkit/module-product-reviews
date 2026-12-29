<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Model\StoreManagerInterface;

/** No order or customer identifiers leave this service. */
class PurchaseEvidence
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $stores,
        private readonly PurchasePolicy $policy,
        private readonly Settings $settings,
        private readonly Json $json
    ) {
    }

    public function byReview(array $ids, int $storeId): array
    {
        if (!$ids) {
            return [];
        }
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(...);
        $reviews = $db->fetchAll($db->select()
            ->from(['r' => $table('review')], ['review_id', 'created_at', 'product_id' => 'entity_pk_value'])
            ->join(['s' => $table('review_store')], 'r.review_id = s.review_id', ['store_id'])
            ->join(['d' => $table('review_detail')], 'r.review_id = d.review_id', ['customer_id'])
            ->joinLeft(['i' => $table('kramkit_review_import')], 'i.review_id = r.review_id', ['imported' => 'review_id'])
            ->joinLeft(['p' => $table('kramkit_review_invitation_proof')], 'p.review_id = r.review_id', [
                'order_item_id', 'proof_store' => 'store_id', 'incentive_disclosure'
            ])
            ->where('s.store_id = ?', $storeId)->where('r.review_id IN (?)', $ids));
        $website = (int)$this->stores->getStore($storeId)->getWebsiteId();
        $items = $this->purchases($reviews, $website);
        $result = [];
        foreach ($reviews as $review) {
            $review['website_id'] = $website;
            $id = (int)$review['review_id'];
            $result[$id] = $this->explain($review, $items);
        }
        return $result;
    }

    public function purchased(int $customerId, int $productId, int $storeId): bool
    {
        $review = [
            'customer_id' => $customerId,
            'product_id' => $productId,
            'website_id' => (int)$this->stores->getStore($storeId)->getWebsiteId(),
            'store_id' => $storeId,
            'created_at' => gmdate('Y-m-d H:i:s')
        ];
        return $this->explain($review, $this->purchases([$review], $review['website_id']))['verified'];
    }

    private function purchases(array $reviews, int $website): array
    {
        $customers = array_filter(array_unique(array_column($reviews, 'customer_id')));
        $items = array_filter(array_unique(array_column($reviews, 'order_item_id')));
        if (!$customers && !$items) {
            return [];
        }
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(...);
        $query = $db->select()->from(['i' => $table('sales_order_item')], [
            'item_id', 'product_id', 'product_type', 'is_virtual', 'qty_ordered', 'qty_shipped',
            'qty_invoiced', 'qty_canceled', 'qty_refunded', 'product_options'
        ])->join(['o' => $table('sales_order')], 'o.entity_id = i.order_id', [
            'state', 'ordered_at' => 'created_at', 'customer_id', 'customer_is_guest', 'store_id'
        ])->join(['s' => $table('store')], 'o.store_id = s.store_id', ['website_id'])
            ->joinLeft(
                ['c' => $table('sales_order_item')],
                'c.parent_item_id = i.item_id AND c.order_id = o.entity_id',
                ['child_id' => 'product_id']
            )
            ->where('s.website_id = ?', $website)
            ->where('i.product_id IN (?)', array_unique(array_column($reviews, 'product_id')))
            ->where('i.parent_item_id IS NULL')
            ->where($db->quoteInto('o.customer_id IN (?)', $customers ?: [0]) . ' OR '
                . $db->quoteInto('i.item_id IN (?)', $items ?: [0]));
        return $db->fetchAll($query);
    }

    private function explain(array $review, array $items): array
    {
        $variants = [];
        $reason = !empty($review['imported']) ? 'imported' : 'no_matching_purchase';
        $verified = false;
        foreach ($items as $item) {
            $decision = $this->policy->evaluate($review, $item);
            if (!in_array($decision, ['fulfilled', 'refunded'], true)) {
                if (!$verified && in_array($decision, ['ineligible_state', 'unfulfilled', 'variant_unconfirmed'], true)) {
                    $reason = $decision;
                }
                continue;
            }
            $verified = true;
            $reason = $reason === 'fulfilled' ? $reason : $decision;
            $variants[(int)$item['child_id']] = $item;
        }
        $variant = '';
        if (count($variants) === 1 && $this->settings->value('show_options', (int)$review['store_id'])) {
            $variant = $this->options(reset($variants));
        }
        return [
            'verified' => $verified,
            'reason' => $reason,
            'variant' => $variant,
            'disclosure' => (string)($review['incentive_disclosure'] ?? '')
        ];
    }

    private function options(array $item): string
    {
        if ($item['product_type'] !== 'configurable' || !$item['product_options']) {
            return '';
        }
        try {
            $options = $this->json->unserialize($item['product_options']);
        } catch (\InvalidArgumentException) {
            return '';
        }
        $labels = [];
        foreach ((array)($options['attributes_info'] ?? []) as $option) {
            if (is_string($option['label'] ?? null) && is_string($option['value'] ?? null)) {
                $labels[] = $option['label'] . ' — ' . $option['value'];
            }
        }
        return mb_substr(implode(', ', $labels), 0, 160);
    }
}
