<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model;

/** Evaluate only fulfilled historical purchases. A refund is a separate event. */
class PurchasePolicy
{
    public function evaluate(array $review, array $item): string
    {
        if (!empty($review['imported']) || (int)$review['website_id'] < 1
            || (int)$review['website_id'] !== (int)$item['website_id']
            || (int)$review['product_id'] !== (int)$item['product_id']
            || !$item['ordered_at'] || $item['ordered_at'] > $review['created_at']
        ) {
            return 'outside_scope';
        }
        if (!empty($review['order_item_id'])) {
            if ((int)$review['order_item_id'] !== (int)$item['item_id']
                || (int)$review['proof_store'] !== (int)$review['store_id']
                || (int)$review['store_id'] !== (int)$item['store_id']
            ) {
                return 'invalid_invitation';
            }
        } elseif (empty($review['customer_id']) || !empty($item['customer_is_guest'])
            || (int)$review['customer_id'] !== (int)$item['customer_id']
        ) {
            return 'identity_unconfirmed';
        }
        if (!in_array($item['state'], ['processing', 'complete', 'closed'], true)) {
            return 'ineligible_state';
        }
        $fulfilled = min(
            (float)$item['qty_ordered'] - (float)$item['qty_canceled'],
            (float)($item['is_virtual'] ? $item['qty_invoiced'] : $item['qty_shipped'])
        );
        if ($fulfilled <= 0) {
            return 'unfulfilled';
        }
        if ($item['product_type'] === 'configurable' && empty($item['child_id'])) {
            return 'variant_unconfirmed';
        }

        return (float)$item['qty_refunded'] >= $fulfilled ? 'refunded' : 'fulfilled';
    }
}
