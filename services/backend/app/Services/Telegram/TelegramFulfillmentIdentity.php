<?php

namespace App\Services\Telegram;

/** Confirmation identity of the selected existing fulfilment quote, not the live stock count or relative date label; pickup binds its absolute readiness date. */
final class TelegramFulfillmentIdentity
{
    public static function signature(array $selected, array $selection = []): string
    {
        $ids = array_map(fn (array $row): int => (int) $row['id'], $selection['additional_services'] ?? []);
        sort($ids, SORT_NUMERIC);
        $allocations = array_map(self::source(...), $selected['warehouse_allocations'] ?? []);
        usort($allocations, fn ($a, $b) => [$a['warehouse_id'], $a['profile_id']] <=> [$b['warehouse_id'], $b['profile_id']]);
        $address = $selected['address_directory'] ?? null;
        if (is_array($address)) {
            $address = array_intersect_key($address, array_flip(['version', 'external_id', 'gar_guid', 'object_id', 'kladr_code', 'source', 'label', 'details', 'latitude', 'longitude', 'coordinate_source', 'coordinate_precision']));
            $address['path'] = array_map(fn (array $node): array => array_intersect_key($node, array_flip(['kind', 'externalId', 'kladrCode', 'source', 'name'])), $selected['address_directory']['path'] ?? []);
        }
        $identity = [
            'version' => 1,
            'selection' => [
                'region_id' => isset($selection['region_id']) ? (int) $selection['region_id'] : null,
                'delivery_type' => $selection['delivery_type'] ?? ($selected['mode'] ?? 'delivery'),
                'directory_external_id' => $selection['directory_external_id'] ?? null,
                'pickup_directory_external_id' => $selection['pickup_directory_external_id'] ?? null,
                'warehouse_id' => isset($selection['warehouse_id']) ? (int) $selection['warehouse_id'] : null,
                'store_id' => isset($selection['store_id']) ? (int) $selection['store_id'] : null,
                'handling_type_id' => isset($selection['delivery_handling_type_id']) ? (int) $selection['delivery_handling_type_id'] : null,
                'floor' => isset($selection['delivery_floor']) ? (int) $selection['delivery_floor'] : null,
                'assembly' => (bool) ($selection['requires_assembly'] ?? false),
                'services' => $ids,
            ],
            'selected' => self::source($selected),
            'mode' => $selected['mode'] ?? 'delivery',
            'address' => $selected['address'] ?? null,
            'address_directory' => $address,
            'allocations' => $allocations,
        ];

        return hash_hmac('sha256', 'telegram-fulfilment:'.json_encode(self::canonical($identity), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION), (string) config('app.key'));
    }

    private static function source(array $source): array
    {
        $items = array_map(fn (array $item): array => [
            'product_id' => (int) $item['product_id'],
            'quantity' => (int) ($item['quantity'] ?? $item['requested_quantity']),
            'preorder_quantity' => (int) ($item['preorder_quantity'] ?? 0),
        ], $source['items'] ?? []);
        usort($items, fn ($a, $b) => [$a['product_id'], $a['quantity'], $a['preorder_quantity']] <=> [$b['product_id'], $b['quantity'], $b['preorder_quantity']]);
        $services = array_map(fn (array $service): array => ['id' => (int) $service['id'], 'name' => $service['name'] ?? null,
            'price_cents' => self::cents($service['price'] ?? 0), 'price_type' => $service['price_type'] ?? null], $source['additional_services'] ?? []);
        usort($services, fn ($a, $b) => $a['id'] <=> $b['id']);
        $costs = [];
        foreach (['delivery_cost', 'transport_cost', 'handling_cost', 'assembly_cost', 'additional_services_cost', 'total_fulfillment_cost', 'base_price', 'pickup_cost', 'free_delivery_threshold'] as $name) {
            $costs[$name] = isset($source[$name]) ? self::cents($source[$name]) : null;
        }
        $backorder = array_map(fn (array $item): array => ['product_id' => (int) $item['product_id'], 'quantity' => (int) $item['quantity']], $source['backorder_items'] ?? []);
        usort($backorder, fn ($a, $b) => [$a['product_id'], $a['quantity']] <=> [$b['product_id'], $b['quantity']]);

        return [
            'warehouse_id' => isset($source['warehouse_id']) ? (int) $source['warehouse_id'] : null,
            'store_id' => isset($source['store_id']) ? (int) $source['store_id'] : null,
            'profile_id' => isset($source['profile_id']) ? (int) $source['profile_id'] : null,
            'warehouse_fingerprint' => $source['warehouse_fingerprint'] ?? null,
            'profile_fingerprint' => $source['profile_fingerprint'] ?? null,
            'store_fingerprint' => $source['store_fingerprint'] ?? null,
            'stock_mode' => $source['stock_mode'] ?? null,
            'costs' => $costs,
            'assembly' => (bool) ($source['requires_assembly'] ?? false),
            'has_preorders' => (bool) ($source['has_preorders'] ?? false),
            'contains_backorder' => (bool) ($source['contains_backorder'] ?? false),
            'backorder_items' => $backorder,
            ...(! empty($source['pickup_signature']) ? ['pickup_signature' => $source['pickup_signature']] : []),
            'items' => $items,
            'services' => $services,
        ];
    }

    private static function cents(mixed $value): int
    {
        return (int) round((float) $value * 100);
    }

    private static function canonical(array $value): array
    {
        if (! array_is_list($value)) { ksort($value, SORT_STRING); }
        foreach ($value as &$item) { if (is_array($item)) { $item = self::canonical($item); } }
        unset($item);

        return $value;
    }
}
