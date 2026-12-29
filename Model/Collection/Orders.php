<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Collection;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Helper\Product as ProductHelper;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Model\Order;
use Magento\Store\Model\StoreManagerInterface;

class Orders
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ProductRepositoryInterface $products,
        private readonly ProductHelper $catalog,
        private readonly StoreManagerInterface $stores,
        private readonly Contacts $contacts,
        private readonly Policy $policy,
        private readonly Queue $queue
    ) {
    }

    /** @return array<int, array<string, mixed>> */
    public function candidates(int $after, int $now, array $storeIds): array
    {
        $db = $this->resource->getConnection();
        return $db->fetchAll($db->select()->from($this->resource->getTableName('sales_order'), [
            'entity_id', 'store_id', 'customer_id', 'customer_is_guest', 'customer_email', 'state', 'created_at',
        ])->where('store_id IN (?)', $storeIds)->where('created_at >= ?', Queue::utc($now - 180 * 86400))
            ->where('entity_id > ?', $after)->where('state IN (?)', [Order::STATE_PROCESSING, Order::STATE_COMPLETE])
            ->order('entity_id ASC')->limit(150));
    }

    /** @return array<string, mixed>|null */
    public function find(int $orderId): ?array
    {
        $db = $this->resource->getConnection();
        return $db->fetchRow($db->select()->from($this->resource->getTableName('sales_order'), [
            'entity_id', 'store_id', 'customer_id', 'customer_is_guest', 'customer_email', 'state', 'created_at',
        ])->where('entity_id = ?', $orderId)) ?: null;
    }

    /**
     * Fulfillment service or merchant attest the whole shipment has been delivered.
     */
    public function confirmDelivery(int $orderId, int $when): void
    {
        $order = $this->find($orderId);
        if ($order === null || $when > time() || $when < Queue::timestamp($order['created_at'])) {
            throw new LocalizedException(__('Enter an existing order and a delivery time between purchase and now.'));
        }
        $this->resource->getConnection()->insertOnDuplicate(
            $this->resource->getTableName('kramkit_review_delivery_receipt'),
            ['order_id' => $orderId, 'delivered_at' => Queue::utc($when)],
            ['delivered_at']
        );
    }

    /**
     * Use the order's original store and recipient. Report reasons for every covered order item.
     *
     * @param array<string, mixed> $order
     * @param array<string, mixed> $settings
     * @param int[]|null $offered
     * @return array<string, mixed>
     */
    public function evaluate(array $order, array $settings, int $now, ?array $offered = null): array
    {
        $result = ['reason' => 'ready', 'due_at' => $now, 'items' => [], 'decisions' => []];
        $storeId = (int)$order['store_id'];
        $guest = (bool)$order['customer_is_guest'] || !(int)$order['customer_id'];
        $store = $this->stores->getStore($storeId);
        $audience = $settings['audience'];
        $reason = match (true) {
            !$storeId || !$store->isActive() => 'store_inactive',
            $offered === null && $settings['transport'] === 'off' => 'transport_off',
            !$settings['reviews_active'] => 'native_reviews_disabled',
            $offered === null && $settings['campaign'] === '' => 'invalid_campaign',
            $offered === null && !in_array($settings['trigger'], ['shipment', 'delivery'], true) => 'invalid_trigger',
            $offered === null && $audience !== 'all' && $audience !== ($guest ? 'guest' : 'customer') => 'audience_excluded',
            $offered === null && $settings['cap'] === 0 => 'contact_cap_disabled',
            !in_array($order['state'], [Order::STATE_PROCESSING, Order::STATE_COMPLETE], true) => 'order_ineligible',
            $offered === null && Queue::timestamp($order['created_at']) < $now - $settings['lookback_days'] * 86400
                => 'order_too_old',
            default => null,
        };
        if ($reason !== null) {
            return array_replace($result, ['reason' => $reason]);
        }
        try {
            $result['recipient'] = $this->contacts->digest((string)$order['customer_email']);
        } catch (LocalizedException) {
            return array_replace($result, ['reason' => 'invalid_contact']);
        }
        $reason = $offered === null ? $this->contacts->blocked($result['recipient'], $storeId) : null;
        if ($reason !== null) {
            return array_replace($result, ['reason' => $reason]);
        }

        $db = $this->resource->getConnection();
        $items = $db->fetchAll($db->select()->from($this->resource->getTableName('sales_order_item'), [
            'item_id', 'product_id', 'product_type', 'is_virtual', 'name', 'qty_ordered', 'qty_canceled',
            'qty_refunded', 'qty_shipped',
        ])->where('order_id = ?', (int)$order['entity_id'])->where('parent_item_id IS NULL')->order('item_id ASC'));
        $shipments = $db->fetchAssoc($db->select()
            ->from(['item' => $this->resource->getTableName('sales_shipment_item')], [
                'order_item_id', 'qty' => 'SUM(item.qty)', 'last_shipment' => 'MAX(shipment.created_at)',
            ])->joinInner(
                ['shipment' => $this->resource->getTableName('sales_shipment')],
                'shipment.entity_id = item.parent_id',
                []
            )->where('shipment.order_id = ?', (int)$order['entity_id'])->group('item.order_item_id'));
        $delivered = $offered === null && $settings['trigger'] === 'delivery' ? $db->fetchOne($db->select()->from(
            $this->resource->getTableName('kramkit_review_delivery_receipt'),
            ['delivered_at']
        )->where('order_id = ?', (int)$order['entity_id'])) : null;

        $waiting = false;
        foreach ($items as $item) {
            $id = (int)$item['item_id'];
            if ($offered !== null && !in_array($id, $offered, true)) {
                continue;
            }
            $shipment = $shipments[$id] ?? null;
            $refunded = (float)$item['qty_refunded'];
            $needed = (float)$item['qty_ordered'] - (float)$item['qty_canceled'] - $refunded;
            $retained = min((float)($shipment['qty'] ?? 0), (float)$item['qty_shipped']) - $refunded;
            $reason = match (true) {
                (bool)$item['is_virtual'] || !in_array($item['product_type'], ['simple', 'configurable'], true)
                    => 'product_type_excluded',
                $needed <= 0 => 'cancelled_or_refunded',
                $shipment === null || $retained < $needed => 'awaiting_shipment',
                $offered === null && $settings['trigger'] === 'delivery' && (!$delivered || $delivered < $shipment['last_shipment'])
                    => 'awaiting_delivery',
                !$this->visible((int)$item['product_id'], $storeId, (int)$store->getWebsiteId())
                    => 'product_unavailable',
                default => 'ready',
            };
            $result['decisions'][$id] = $reason;
            if ($reason === 'awaiting_shipment' || $reason === 'awaiting_delivery') {
                $waiting = true;
            }
            if ($reason !== 'ready') {
                continue;
            }
            $fulfilled = $delivered ?: $shipment['last_shipment'];
            $delay = $settings['delay_by_type'][$item['product_type']] ?? $settings['delay_days'];
            $result['due_at'] = max($result['due_at'], Queue::timestamp($fulfilled) + $delay * 86400);
            $result['items'][$id] = [
                'product_id' => (int)$item['product_id'],
                'name' => (string)$item['name'],
            ];
        }

        if ($offered !== null) {
            $result['reason'] = $result['items'] ? 'ready' : 'no_eligible_items';
            return $result;
        }
        if ($waiting) {
            $result['reason'] = 'awaiting_fulfillment';
        } elseif (!$result['items']) {
            $result['reason'] = 'no_eligible_items';
        } elseif (count($result['items']) > 25) {
            $result['reason'] = 'order_item_limit';
        } else {
            $result['due_at'] = $this->policy->nextContactTime($settings, $result['due_at']);
            $next = $this->queue->capRelease($result['recipient'], $settings['cap'], $settings['cap_days'], $now);
            if ($next !== null && $next >= $result['due_at']) {
                $result['reason'] = 'contact_cap';
                $result['due_at'] = $this->policy->nextContactTime($settings, $next);
            } elseif ($result['due_at'] > $now) {
                $result['reason'] = 'delivery_window';
            }
        }
        return $result;
    }

    private function visible(int $productId, int $storeId, int $websiteId): bool
    {
        try {
            $product = $this->products->getById($productId, false, $storeId, true);
            return $this->catalog->canShow($product) && in_array($websiteId, array_map('intval', $product->getWebsiteIds()), true);
        } catch (NoSuchEntityException) {
            return false;
        }
    }
}
