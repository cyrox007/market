<?php

namespace App\Services\Integration;

use Illuminate\Support\Facades\DB;

/** Two fixed, explicitly synthetic snapshots. Never query business tables. */
final class OneCTestOrders
{
    public const IDS = [
        'TEST-1C-20261229-001' => 900000001,
        'TEST-1C-20261229-002' => 900000002,
    ];

    public const TABLE = 'onec_test_order_acknowledgements';

    public function all(): array
    {
        $state = DB::table(self::TABLE)->whereIn('number', array_keys(self::IDS))->get()->keyBy('number');
        abort_unless($state->count() === count(self::IDS), 503, 'Тестовый набор не инициализирован.');

        $result = [];
        foreach (self::IDS as $number => $id) {
            $result[] = $this->snapshot($number, $id, $state[$number]);
        }

        return $result;
    }

    public function acknowledge(array $numbers, string $stage): array
    {
        abort_unless(in_array($stage, ['order', 'payment'], true), 422);
        // Exact fixture allow-list BEFORE the transaction; never actual orders.
        abort_unless(array_diff($numbers, array_keys(self::IDS)) === [], 404, 'Тестовый заказ не найден.');

        return DB::transaction(function () use ($numbers, $stage): array {
            $rows = DB::table(self::TABLE)->whereIn('number', $numbers)->orderBy('number')->lockForUpdate()->get()->keyBy('number');
            abort_unless($rows->count() === count($numbers), 503, 'Тестовый набор не инициализирован.');
            if ($stage === 'payment') {
                abort_if($rows->contains(fn ($row) => ! $row->exported_to_1c), 409, 'Сначала подтвердите приём заказа в 1С.');
            }
            $column = $stage === 'order' ? 'exported_to_1c' : 'payment_exported_to_1c';
            $pending = $rows->filter(fn ($row) => ! $row->{$column})->keys()->all();
            if ($pending !== []) {
                DB::table(self::TABLE)->whereIn('number', $pending)->update([$column => true]);
                foreach ($pending as $number) {
                    $rows[$number]->{$column} = true;
                }
            }

            return [
                'orders' => array_map(fn (string $number): array => [
                    'number' => $number,
                    'exported_to_1c' => (bool) $rows[$number]->exported_to_1c,
                    'payment_exported_to_1c' => (bool) $rows[$number]->payment_exported_to_1c,
                ], $numbers),
                'marked_count' => count($pending),
                'already_exported_count' => count($numbers) - count($pending),
            ];
        }, 3);
    }

    private function snapshot(string $number, int $id, object $state): array
    {
        $pickup = $number === 'TEST-1C-20261229-002';
        $suffix = $pickup ? '002' : '001';
        $total = $pickup ? '2.00' : '3.00';
        $deliveryCost = $pickup ? '0.00' : '1.00';
        $paidAt = '2026-12-29T09:01:00.000000Z';
        $address = [
            'text' => $pickup ? 'обл. Тульская, г. Тула, ул. 5-я Криволученская, д. 5' : 'Тула, TEST — синтетический адрес доставки',
            'directory_external_id' => 'TEST-ADDRESS-'.$suffix, 'gar_guid' => null, 'kladr_code' => null,
            'building_kladr_code' => null, 'kladr_level' => null, 'kladr_hierarchy' => [], 'details' => null,
        ];

        return [
            'id' => $id, 'number' => $number, 'is_test' => true,
            'exported_to_1c' => (bool) $state->exported_to_1c, 'payment_exported_to_1c' => (bool) $state->payment_exported_to_1c,
            'status' => 'assembling', 'status_label' => 'Собирается',
            'created_at' => '2026-12-29T08:00:00.000000Z', 'updated_at' => '2026-12-29T09:02:00.000000Z',
            'cooling_until' => '2026-12-29T09:00:00.000000Z',
            'comment' => 'TEST: только тестовая база 1С; нет реального заказа, платежа или кассового документа.',
            'customer' => ['name' => 'TEST 1С '.$suffix, 'phone' => '+70000000000', 'email' => 'test-1c-'.$suffix.'@example.invalid'],
            'payment' => [
                'method_code' => 'card_sberbank', 'method_name' => 'TEST — оплата картой', 'is_paid' => true,
                'transactions' => [[
                    'id' => $id + 20, 'method_code' => 'card_sberbank', 'gateway' => 'sberbank_acquiring',
                    'remote_id' => 'TEST-PAYMENT-'.$suffix, 'status' => 'paid', 'currency' => 'RUB',
                    'amount' => $total, 'amount_paid' => $total, 'paid_at' => $paidAt,
                    'bank_paid_at' => $paidAt, 'confirmed_at' => $paidAt, 'paid_at_source' => 'bank_deposited_date',
                ]],
                'refunds' => [],
            ],
            'fiscal_receipts' => [[
                'id' => $id + 40, 'record_type' => 'market_intent', 'payment_id' => $id + 20,
                'provider' => 'ferma', 'provider_receipt_id' => 'TEST-RECEIPT-'.$suffix,
                'operation_id' => 'TEST-FISCAL-'.$suffix, 'operation_type' => null, 'receipt_type' => null,
                'kind' => 'prepayment', 'state' => 'issued', 'amount_minor' => $pickup ? 200 : 300,
                'issued_at' => '2026-12-29T09:02:00.000000Z', 'issued_at_local' => null,
                'receipt_number_in_shift' => '910'.$suffix, 'shift_number' => '900'.$suffix,
                'cash_register_number' => '0000000000000000', 'fiscal_storage_number' => '0000000000000000',
                'fiscal_document_number' => '920'.$suffix, 'fiscal_sign' => '0000000000',
                'ofd_inn' => null, 'receipt_url' => null,
            ]],
            'amounts' => ['currency' => 'RUB', 'subtotal' => '2.00', 'delivery_total' => $deliveryCost,
                'handling_in_delivery' => '0.00', 'assembly' => '0.00', 'additional_services' => '0.00', 'total' => $total],
            'delivery' => [
                'type' => $pickup ? 'pickup' : 'delivery', 'date' => '2026-12-30', 'time' => null,
                'days_min' => 1, 'days_max' => 1, 'floor' => null, 'requires_assembly' => false, 'handling' => null,
                'address' => $pickup ? null : $address,
                'pickup' => $pickup ? [
                    'warehouse_id' => 3, 'warehouse_external_id' => 'Ту00001', 'store_id' => null,
                    'point_name' => 'TEST — Тула, склад 3', 'address' => $address,
                    'hours' => null, 'opening_hours' => null, 'timezone' => 'Europe/Moscow',
                ] : null,
            ],
            'fulfillment' => [
                'multi_warehouse' => false, 'warehouse_external_id' => 'Ту00001',
                'warehouse_allocations' => [[
                    'warehouse_id' => 3, 'warehouse_external_id' => 'Ту00001',
                    'items' => [['product_id' => 37873, 'quantity' => 1, 'preorder_quantity' => 0]],
                ]],
            ],
            'bundle_snapshot' => null, 'additional_services' => [],
            'items' => [[
                'line_id' => $id + 10, 'product_id' => 37873, 'product_external_id' => 'TEST00001',
                'sku' => 'QA-SBER-2-B7C4', 'parent_name' => null, 'name' => 'TEST — синтетический товар 2 ₽',
                'quantity' => 1, 'unit_price' => '2.00', 'line_total' => '2.00', 'display_source' => 'snapshot',
                'colors' => [], 'materials' => [], 'configuration' => [], 'specifications' => [],
                'bundle' => null, 'bundle_pricing' => null,
            ]],
            'status_history' => [
                ['status' => 'assembling', 'occurred_at' => '2026-12-29T09:02:00.000000Z'],
                ['status' => 'accepted', 'occurred_at' => $paidAt],
            ],
        ];
    }
}
