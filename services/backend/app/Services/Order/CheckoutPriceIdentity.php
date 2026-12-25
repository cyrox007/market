<?php

namespace App\Services\Order;

/** Confirmation of the exact server-computed goods lines, not merely their sum.
 * Do not include timestamps, ordinary-rule diagnostics or offer secrets. */
final class CheckoutPriceIdentity
{
    public function signature(array $pricedItems, ?array $directBundle = null): string
    {
        $rows = array_map(static function (array $line) use ($directBundle): array {
            $snapshot = $line['pricing_snapshot'] ?? [];
            $bundle = $snapshot['bundle'] ?? $directBundle;

            return [
                'product_id' => (int) $line['product_id'],
                'quantity' => (int) $line['quantity'],
                'unit_cents' => (int) round((float) $line['price'] * 100),
                'cart_item_id' => isset($line['cart_item_id']) || isset($bundle['cart_item_id'])
                    ? (int) ($line['cart_item_id'] ?? $bundle['cart_item_id']) : null,
                'bundle_id' => isset($bundle['bundle_id']) ? (int) $bundle['bundle_id'] : null,
                'primary_sku_id' => isset($bundle['primary_sku_id']) ? (int) $bundle['primary_sku_id'] : null,
                'bundle_quantity' => isset($bundle['bundle_quantity']) ? (int) $bundle['bundle_quantity'] : null,
                'private_offer_id' => isset($snapshot['private_offer_id']) ? (int) $snapshot['private_offer_id'] : null,
                'expired_offer' => (bool) ($line['expired_offer'] ?? false),
            ];
        }, $pricedItems);
        // DB row order and JSON map key order are immaterial; multiplicity remains intact.
        usort($rows, static fn (array $a, array $b) => $a <=> $b);

        return hash_hmac('sha256', json_encode($rows, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    public function subtotal(array $pricedItems): float
    {
        return array_sum(array_map(static fn (array $line): int => (int) round((float) $line['price'] * 100) * (int) $line['quantity'], $pricedItems)) / 100;
    }
}
