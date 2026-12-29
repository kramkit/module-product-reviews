<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit;

use KramKit\ProductReviews\Model\PurchasePolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PurchasePolicyTest extends TestCase
{
    /** Cross identity, website, product, time, fulfillment, cancellation, refund and provenance. */
    public static function scenarios(): iterable
    {
        foreach (['account', 'guest', 'invited', 'wrong_item', 'wrong_store'] as $identity) {
            foreach (['simple', 'grouped', 'virtual', 'configurable', 'missing_child'] as $kind) {
                foreach (['complete', 'processing', 'closed', 'canceled', 'holded'] as $state) {
                    foreach (['original','another_site','different_product','later','import','unshipped',
                        'canceled_item','partial_return','full_return'] as $change) {
                        yield implode('/', [$identity, $kind, $state, $change]) => [$identity, $kind, $state, $change];
                    }
                }
            }
        }
    }

    #[DataProvider('scenarios')]
    public function testEvidence(string $identity, string $kind, string $state, string $change): void
    {
        $proof = in_array($identity, ['invited', 'wrong_item', 'wrong_store'], true);
        $review = [
            'store_id' => 2, 'website_id' => 1, 'product_id' => 30,
            'customer_id' => $identity === 'account' ? 42 : null,
            'order_item_id' => $proof ? 10 : null, 'proof_store' => $identity === 'wrong_store' ? 1 : 2,
            'created_at' => '2026-03-02 11:00:00', 'imported' => $change === 'import'
        ];
        $fulfilled = $change === 'unshipped' ? 0 : 2;
        $item = [
            'website_id' => $change === 'another_site' ? 9 : 1, 'store_id' => 2,
            'product_id' => $change === 'different_product' ? 31 : 30,
            'customer_id' => $identity === 'account' ? 42 : null, 'customer_is_guest' => $identity !== 'account',
            'item_id' => $identity === 'wrong_item' ? 11 : 10, 'state' => $state,
            'ordered_at' => $change === 'later' ? '2026-04-01 00:00:00' : '2026-03-01 00:00:00',
            'product_type' => $kind === 'missing_child' ? 'configurable' : $kind,
            'child_id' => $kind === 'configurable' ? 32 : null,
            'qty_ordered' => 3, 'qty_canceled' => $change === 'canceled_item' ? 3 : 1,
            'qty_refunded' => match ($change) {
            'full_return' => 2, 'partial_return' => 1, default => 0
            },
            'is_virtual' => $kind === 'virtual',
            'qty_shipped' => $kind === 'virtual' ? 0 : $fulfilled,
            'qty_invoiced' => $kind === 'virtual' ? $fulfilled : 3
        ];
        $eligible = in_array($identity, ['account', 'invited'], true) && $kind !== 'missing_child'
            && in_array($state, ['complete', 'closed', 'processing'], true)
            && in_array($change, ['original', 'full_return', 'partial_return'], true);
        $actual = (new PurchasePolicy())->evaluate($review, $item);
        self::assertSame($eligible, in_array($actual, ['fulfilled', 'refunded'], true));
        self::assertSame($eligible && $change === 'full_return', $actual === 'refunded');
    }
}
