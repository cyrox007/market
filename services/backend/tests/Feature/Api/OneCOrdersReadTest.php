<?php

namespace Tests\Feature\Api;

use App\Models\Inventory\PhysicalSite;
use App\Models\Inventory\Warehouse;
use App\Models\Order\Order;
use App\Models\Page\Store;
use App\Services\Shipping\WarehousePickup;
use App\Models\Order\OrderItem;
use App\Models\Product\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OneCOrdersReadTest extends TestCase
{
    private const TOKEN = 'test-only-1c-orders-token-with-at-least-32-characters';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'onec_orders_read.enabled' => true,
            'onec_orders_read.token' => self::TOKEN,
        ]);
    }

    private function requestList(array $query = [])
    {
        return $this->withHeader('X-1C-Orders-Token', self::TOKEN)
            ->getJson('/api/v1/integration/1c/orders'.($query ? '?'.http_build_query($query) : ''));
    }

    private function createReleased(array $fields = []): Order
    {
        $attributes = array_replace([
            'cooling_until' => now()->subHours(2),
            'status' => 'assembling',
            'payment_method' => null,
        ], $fields);

        // Some intentionally inconsistent/legacy rows cannot be written via
        // Order::saving (which correctly blocks real business transitions).
        // Insert as manager_processing and mutate the test fixture directly.
        $wantedStatus = $attributes['status'];
        $unsafe = in_array($wantedStatus, ['new', 'awaiting_payment', 'accepted'], true)
            || ($attributes['cooling_until'] !== null
                && \Illuminate\Support\Carbon::parse($attributes['cooling_until'])->isFuture()
                && in_array($wantedStatus, ['assembling', 'assembled', 'shipped', 'in_transit', 'delivered'], true));
        if ($unsafe) {
            $attributes['status'] = 'manager_processing';
        }

        $order = Order::factory()->create($attributes);
        if ($unsafe) {
            DB::table('orders')->where('id', $order->id)->update(['status' => $wantedStatus]);
            return $order->fresh();
        }

        return $order;
    }

    public function test_actual_payment_and_late_fiscal_documents_are_exported_without_changing_acknowledgements(): void
    {
        $order = $this->createReleased(['total' => 3500, 'payment_method' => 'test-fiscal']);
        $method = \App\Models\Payment\PaymentMethod::create(['name' => 'Тест', 'code' => 'test-fiscal', 'gateway' => 'sberbank_acquiring']);
        $payment = $order->payments()->create(['payment_method_id' => $method->id, 'currency' => 'RUB',
            'amount' => 3500, 'amount_paid' => 1200, 'status' => 'partially_paid', 'data' => ['secret' => 'never-export-raw-bank']]);
        $payment->history()->create(['old_status' => 'pending', 'new_status' => 'paid']);
        DB::table('payment_history')->where('payment_id', $payment->id)->update(['created_at' => '2026-12-01 12:00:00']);
        $receipt = \App\Models\Payment\FiscalReceipt::create([
            'order_id' => $order->id, 'payment_id' => $payment->id, 'operation' => 'test-1c-actual', 'provider' => 'ferma',
            'kind' => 'prepayment', 'state' => 'checking', 'amount_minor' => 120000, 'payload' => ['secret' => 'never-export-raw-receipt'],
        ]);
        \App\Models\Payment\PaymentRefund::withoutEvents(function () use ($payment): void {
            \App\Models\Payment\PaymentRefund::create(['payment_id' => $payment->id, 'refund_id' => 'verified-refund', 'amount' => 250,
                'gateway' => 'sberbank_acquiring', 'status' => 'completed', 'meta' => ['verified_at' => '2026-12-02', 'secret' => 'never-export-raw-refund']]);
            \App\Models\Payment\PaymentRefund::create(['payment_id' => $payment->id, 'refund_id' => 'pending-refund', 'amount' => 100,
                'gateway' => 'sberbank_acquiring', 'status' => 'pending', 'meta' => []]);
        });
        $result = $this->requestList(['order_id' => $order->id])->assertOk()
            ->assertJsonPath('data.0.payment.is_paid', false)
            ->assertJsonPath('data.0.payment.transactions.0.amount_paid', '1200.00')
            ->assertJsonPath('data.0.payment.transactions.0.paid_at', '2026-12-01T12:00:00.000000Z')
            ->assertJsonPath('data.0.payment.transactions.0.paid_at_source', 'local_confirmation')
            ->assertJsonPath('data.0.payment.transactions.0.bank_paid_at', null)
            ->assertJsonPath('data.0.payment.refunds.0.amount', '250.00')
            ->assertJsonPath('data.0.payment.refunds.0.is_confirmed', true)
            ->assertJsonPath('data.0.payment.refunds.1.amount', '100.00')
            ->assertJsonPath('data.0.payment.refunds.1.is_confirmed', false)
            ->assertJsonPath('data.0.fiscal_receipts.0.state', 'checking')
            ->assertJsonPath('data.0.fiscal_receipts.0.shift_number', null);
        $this->assertStringNotContainsString('never-export-raw', $result->getContent());
        DB::table('orders')->where('id', $order->id)->update(['exported_to_1c' => true, 'payment_exported_to_1c' => true]);
        $receipt->update(['state' => 'issued', 'provider_id' => 'ferma-receipt', 'shift_number' => '007',
            'receipt_number_in_shift' => '001', 'issued_at' => '2026-12-01 12:05:00']);
        \App\Models\Payment\SberFiscalDocument::create([
            'order_id' => $order->id, 'payment_id' => $payment->id, 'bank_order_id' => 'a67b0ced-c9a4-4cfb-bce3-b9595afaafc1',
            'provider_receipt_id' => '822c6862-634c-11ee-8c99-0242ac120002', 'receipt_type' => 'sell_refund',
            'amount_minor' => 25000, 'issued_at_local' => '2026-12-02T10:00:00', 'shift_number' => '008',
            'receipt_number_in_shift' => '002',
        ]);
        DB::table('payments')->where('id', $payment->id)->update(['bank_paid_at' => '2026-12-01 11:59:00']);
        $this->requestList()->assertOk()->assertJsonCount(0, 'data');
        $this->requestList(['order_id' => $order->id])->assertOk()->assertJsonCount(2, 'data.0.fiscal_receipts')
            ->assertJsonPath('data.0.payment.transactions.0.paid_at_source', 'bank_deposited_date')
            ->assertJsonPath('data.0.payment.transactions.0.paid_at', '2026-12-01T11:59:00.000000Z')
            ->assertJsonPath('data.0.payment.transactions.0.confirmed_at', '2026-12-01T12:00:00.000000Z')
            ->assertJsonPath('data.0.exported_to_1c', true)
            ->assertJsonPath('data.0.payment_exported_to_1c', true)
            ->assertJsonPath('data.0.fiscal_receipts.0.shift_number', '007')
            ->assertJsonPath('data.0.fiscal_receipts.0.receipt_number_in_shift', '001')
            ->assertJsonPath('data.0.fiscal_receipts.1.record_type', 'bank_document')
            ->assertJsonPath('data.0.fiscal_receipts.1.amount_minor', 25000)
            ->assertJsonPath('data.0.fiscal_receipts.1.issued_at_local', '2026-12-02T10:00:00')
            ->assertJsonPath('data.0.fiscal_receipts.1.issued_at', null);
    }

    public function test_token_is_required_and_feature_is_disabled_by_default(): void
    {
        $this->getJson('/api/v1/integration/1c/orders')->assertUnauthorized();
        $this->withHeader('X-1C-Orders-Token', 'wrong')
            ->getJson('/api/v1/integration/1c/orders')->assertUnauthorized();

        config(['onec_orders_read.enabled' => false]);
        $this->requestList()->assertUnauthorized();

        config(['onec_orders_read.enabled' => true, 'onec_orders_read.token' => 'short']);
        $this->requestList()->assertUnauthorized();
    }

    public function test_cooling_and_pre_release_statuses_are_never_visible_even_by_id(): void
    {
        $released = $this->createReleased();
        $cooling = $this->createReleased(['cooling_until' => now()->addHour()]);
        $legacy = $this->createReleased(['cooling_until' => null]);
        $new = $this->createReleased(['status' => 'new']);
        $manager = $this->createReleased(['status' => 'manager_processing']);
        $awaiting = $this->createReleased(['status' => 'awaiting_payment']);
        $cancelledEarly = $this->createReleased([
            'status' => 'cancelled',
            'cooling_until' => now()->subHours(2),
        ]);
        $cancelledEarly->statusHistory()->create([
            'status' => 'cancelled',
            'created_at' => now()->subHours(3),
        ]);

        $response = $this->requestList()->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $released->id);
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertSame('0', (string) $response->headers->getCacheControlDirective('max-age'));
        foreach ([$cooling, $legacy, $new, $manager, $awaiting, $cancelledEarly] as $hidden) {
            $this->requestList(['order_id' => $hidden->id])
                ->assertOk()->assertJsonCount(0, 'data');
        }
    }

    public function test_cancelled_order_is_visible_only_with_evidence_of_prior_release(): void
    {
        $preRelease = $this->createReleased([
            'status' => 'cancelled',
            'integration_sent_at' => now()->subHours(3),
        ]);
        $postRelease = $this->createReleased([
            'status' => 'cancelled',
            'integration_sent_at' => now()->subHour(),
        ]);
        $historyRelease = $this->createReleased(['status' => 'cancelled']);
        $historyRelease->statusHistory()->create([
            'status' => 'assembling',
            'created_at' => now()->subHour(),
        ]);

        $ids = collect($this->requestList(['status' => 'cancelled'])->assertOk()->json('data'))
            ->pluck('id')->all();
        $this->assertNotContains($preRelease->id, $ids);
        $this->assertContains($postRelease->id, $ids);
        $this->assertContains($historyRelease->id, $ids);
    }

    public function test_filters_combine_and_next_page_uses_stable_id_cursor(): void
    {
        $first = $this->createReleased([
            'status' => 'assembling',
            'delivery_type' => 'delivery',
            'payment_method' => 'cash',
            'created_at' => '2026-11-20 12:00:00',
        ]);
        $second = $this->createReleased([
            'status' => 'assembled',
            'delivery_type' => 'delivery',
            'payment_method' => 'cash',
            'created_at' => '2026-11-21 12:00:00',
        ]);
        $this->createReleased(['status' => 'delivered', 'delivery_type' => 'pickup']);

        $query = [
            'status' => 'assembling,assembled',
            'delivery_type' => 'delivery',
            'payment_method' => 'cash',
            'created_from' => '2026-11-20',
            'created_to' => '2026-11-21',
            'limit' => 1,
        ];

        $page1 = $this->requestList($query)->assertOk()
            ->assertJsonPath('data.0.id', $first->id)
            ->assertJsonPath('meta.has_more', true)
            ->assertJsonPath('meta.next_after_id', $first->id)
            ->assertJsonCount(1, 'data');
        $max = $page1->json('meta.snapshot_max_id');

        $page2 = $this->requestList($query + [
            'after_id' => $first->id,
            'snapshot_max_id' => $max,
        ])->assertOk()
            ->assertJsonPath('data.0.id', $second->id)
            ->assertJsonPath('meta.has_more', false)
            ->assertJsonPath('meta.next_after_id', null);
        $this->assertSame($max, $page2->json('meta.snapshot_max_id'));

        $this->requestList(['number' => $second->number])
            ->assertOk()->assertJsonPath('data.0.id', $second->id);
        $this->requestList(['cooling_from' => now()->addDays(10)->toDateString()])
            ->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_export_filter_is_boolean_and_cannot_bypass_release_or_pagination(): void
    {
        $first = $this->createReleased();
        $second = $this->createReleased(['status' => 'assembled']);
        $third = $this->createReleased();
        $hidden = $this->createReleased(['cooling_until' => now()->addHour()]);
        DB::table('orders')->whereIn('id', [$second->id, $hidden->id])->update(['exported_to_1c' => true]);
        $this->requestList()->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.exported_to_1c', false)->assertJsonPath('data.1.exported_to_1c', true);
        foreach (['true', '1'] as $value) {
            $this->requestList(['exported_to_1c' => $value])->assertOk()->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $second->id)->assertJsonPath('data.0.exported_to_1c', true);
        }
        foreach (['false', '0'] as $value) {
            $page = $this->requestList(['exported_to_1c' => $value, 'limit' => 1])
                ->assertOk()->assertJsonPath('data.0.id', $first->id)->assertJsonPath('meta.has_more', true);
            $this->requestList(['exported_to_1c' => $value, 'limit' => 1,
                'snapshot_max_id' => $page->json('meta.snapshot_max_id'), 'after_id' => $page->json('meta.next_after_id')])
                ->assertOk()->assertJsonPath('data.0.id', $third->id)->assertJsonPath('meta.has_more', false);
        }
        $this->requestList(['exported_to_1c' => 'true', 'order_id' => $hidden->id])->assertOk()->assertJsonCount(0, 'data');
        $this->requestList(['exported_to_1c' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('exported_to_1c');
        $this->requestList(['exported_to_1c' => ['true']])->assertUnprocessable()->assertJsonValidationErrors('exported_to_1c');
    }

    public function test_default_polling_excludes_completed_and_historical_but_explicit_reconciliation_remains(): void
    {
        $new = $this->createReleased();
        $accepted = $this->createReleased();
        $completed = $this->createReleased();
        $historical = $this->createReleased();
        $hidden = $this->createReleased(['status' => 'manager_processing']);
        DB::table('orders')->where('id', $accepted->id)->update(['exported_to_1c' => true]);
        DB::table('orders')->whereIn('id', [$completed->id, $hidden->id])->update(['exported_to_1c' => true, 'payment_exported_to_1c' => true]);
        DB::table('orders')->where('id', $historical->id)->update(['exported_to_1c' => true, 'payment_exported_to_1c' => null]);
        $this->requestList()->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $new->id)->assertJsonPath('data.1.id', $accepted->id)
            ->assertJsonPath('data.1.exported_to_1c', true)->assertJsonPath('data.1.payment_exported_to_1c', false);
        $this->requestList(['status' => 'assembling'])->assertOk()->assertJsonCount(2, 'data');
        $page = $this->requestList(['limit' => 1])->assertOk()
            ->assertJsonPath('data.0.id', $new->id)->assertJsonPath('meta.has_more', true)
            ->assertJsonPath('meta.snapshot_max_id', $accepted->id);
        $this->requestList(['limit' => 1, 'after_id' => $page->json('meta.next_after_id'), 'snapshot_max_id' => $page->json('meta.snapshot_max_id')])
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $accepted->id)->assertJsonPath('meta.has_more', false);
        $this->requestList(['exported_to_1c' => 'false'])->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $new->id);
        $this->requestList(['exported_to_1c' => 'true'])->assertOk()->assertJsonCount(3, 'data');
        $this->requestList(['payment_exported_to_1c' => 'false'])->assertOk()->assertJsonCount(2, 'data');
        $this->requestList(['payment_exported_to_1c' => 'true'])->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $completed->id);
        $this->requestList(['payment_exported_to_1c' => 'unknown'])->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $historical->id);
        $this->requestList(['order_id' => $completed->id])->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.payment_exported_to_1c', true);
        $this->requestList(['number' => $historical->number])->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.payment_exported_to_1c', null);
        $this->requestList(['order_id' => $completed->id, 'payment_exported_to_1c' => 'false'])->assertOk()->assertJsonCount(0, 'data');
        $this->requestList(['order_id' => $hidden->id])->assertOk()->assertJsonCount(0, 'data');
        $this->requestList(['number' => $hidden->number, 'payment_exported_to_1c' => 'true'])->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_rejects_invalid_status_dates_and_page_bounds(): void
    {
        $this->requestList(['status' => 'invalid'])
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->requestList(['created_from' => '2026-11-23', 'created_to' => '2026-11-20'])
            ->assertUnprocessable()->assertJsonValidationErrors('created_to');
        $this->requestList(['limit' => 101])
            ->assertUnprocessable()->assertJsonValidationErrors('limit');
        $this->requestList(['delivery_type' => 'warehouse'])
            ->assertUnprocessable()->assertJsonValidationErrors('delivery_type');
    }

    public function test_exposes_order_line_snapshot_not_current_catalog_and_keeps_missing_identifiers_visible(): void
    {
        $order = $this->createReleased([
            'status' => 'assembling',
            'delivery_type' => 'delivery',
            'subtotal' => 3000,
            'delivery_cost' => 500,
            'assembly_cost' => 0,
            'total' => 3500,
            'address_snapshot' => 'Липецк, улица Старая, 10',
            'fulfillment_snapshot' => [
                'multi_warehouse' => true,
                'address_directory' => [
                    'external_id' => 'building-1',
                    'gar_guid' => 'guid-1',
                    'kladr_code' => '4800001',
                    'details' => ['apartment' => '14'],
                    'path' => [],
                ],
                'warehouse_allocations' => [
                    [
                        'warehouse_id' => 1, 'warehouse_external_id' => 'WH-A',
                        'items' => [['product_id' => 77, 'quantity' => 2, 'preorder_quantity' => 1]],
                    ],
                ],
                'handling_cost' => 200,
                'additional_services_cost' => 0,
            ],
        ]);
        $product = Product::factory()->create(['name' => 'Исторический товар']);
        $item = OrderItem::create([
            'order_id' => $order->id, 'product_id' => $product->id,
            'quantity' => 2, 'price' => 1500, 'total' => 3000,
        ]);
        $snapshot = $item->display_snapshot;
        $this->assertNotNull($snapshot);
        // Simulate an old order whose product was renamed after the purchase.
        $product->update(['name' => 'Новое имя каталога']);
        DB::table('order_items')->where('id', $item->id)->update([
            'name' => 'Историческое название строки',
        ]);

        $response = $this->requestList(['order_id' => $order->id])
            ->assertOk()->assertJsonPath('data.0.id', $order->id)
            ->assertJsonPath('data.0.items.0.name', 'Историческое название строки')
            ->assertJsonPath('data.0.items.0.unit_price', '1500.00')
            ->assertJsonPath('data.0.amounts.total', '3500.00')
            ->assertJsonPath('data.0.amounts.handling_in_delivery', '200.00')
            ->assertJsonPath('data.0.delivery.address.text', 'Липецк, улица Старая, 10')
            ->assertJsonPath('data.0.fulfillment.multi_warehouse', true)
            ->assertJsonPath('data.0.delivery.address.kladr_hierarchy', [])
            ->assertJsonStructure(['data' => [['items' => [['parent_name', 'specifications']]]]])
            ->assertJsonPath('data.0.fulfillment.warehouse_allocations.0.items.0.preorder_quantity', 1)
            ->assertJsonPath('data.0.payment.is_paid', false)
            ->assertJsonMissingPath('data.0.integration_state')
            ->assertJsonMissingPath('data.0.items.0.product.stock');

        $this->assertSame($snapshot['article'] ?? null, $response->json('data.0.items.0.product_external_id'));
        $this->assertSame('snapshot', $response->json('data.0.items.0.display_source'));

        // Missing catalog identifiers remain null, rather than substituting
        // an unrelated internal product ID or silently dropping the line.
        DB::table('order_items')->where('id', $item->id)->update([
            'display_snapshot' => null,
        ]);
        $this->requestList(['order_id' => $order->id])->assertOk()
            ->assertJsonCount(1, 'data.0.items')
            ->assertJsonPath('data.0.items.0.display_source', 'legacy')
            ->assertJsonPath('data.0.items.0.product_external_id', null);
    }

    public function test_pickup_exports_historical_physical_site_address_and_selected_store(): void
    {
        $site = PhysicalSite::create([
            'name' => 'Общий объект',
            'address' => 'Липецк, улица Складская, 10',
            'address_snapshot' => [
                'target' => [
                    'kind' => 'building', 'source' => 'kladr',
                    'externalId' => 'pickup-building-10', 'kladrCode' => '4800000000100',
                ],
                'path' => [
                    ['kind' => 'street', 'source' => 'kladr',
                        'externalId' => '4800000000', 'name' => 'Складская'],
                ],
                'label' => 'Липецк, улица Складская, 10',
            ],
        ]);
        $warehouse = Warehouse::create([
            'name' => 'Главный склад', 'source_type' => 'physical',
            'stock_mode' => 'quantity', 'physical_site_id' => $site->id,
            'is_active' => true, 'pickup_enabled' => true, 'external_id' => 'WH-LIP',
            'latitude' => 52.6, 'longitude' => 39.6,
        ]);
        $store = Store::create([
            'name' => 'Пункт самовывоза', 'slug' => 'lip-pickup-test',
            'phone' => '+79001234567', 'address' => 'Адрес магазина в справочнике',
            'city' => 'Липецк', 'physical_site_id' => $site->id,
            'warehouse_id' => $warehouse->id, 'is_active' => true,
            'pickup_enabled' => true, 'timezone' => 'Europe/Moscow',
        ]);
        $product = Product::factory()->create(['backorder' => false]);
        $warehouse->productStocks()->create(['product_id' => $product->id, 'quantity' => 5]);
        $quote = app(WarehousePickup::class)->select($warehouse->id, $store->id, [
            ['product_id' => $product->id, 'quantity' => 2],
        ], ['latitude' => 52.6, 'longitude' => 39.6]);
        $order = $this->createReleased([
            'delivery_type' => 'pickup',
            'fulfillment_snapshot' => $quote,
            'address_snapshot' => $quote['address_directory']['label'] ?? $quote['address'],
        ]);

        // The source warehouse and store can change after the order is placed.
        $site->update(['address' => 'Новый адрес объекта']);
        $store->update(['name' => 'Новое название магазина']);
        $warehouse->update(['name' => 'Новое название склада']);

        $this->requestList(['order_id' => $order->id, 'delivery_type' => 'pickup'])
            ->assertOk()
            ->assertJsonPath('data.0.delivery.type', 'pickup')
            ->assertJsonPath('data.0.delivery.address', null)
            ->assertJsonPath('data.0.delivery.pickup.warehouse_id', $warehouse->id)
            ->assertJsonPath('data.0.delivery.pickup.warehouse_external_id', 'WH-LIP')
            ->assertJsonPath('data.0.delivery.pickup.store_id', $store->id)
            ->assertJsonPath('data.0.delivery.pickup.point_name', 'Пункт самовывоза')
            ->assertJsonPath('data.0.delivery.pickup.address.text', 'Липецк, улица Складская, 10')
            ->assertJsonPath('data.0.delivery.pickup.address.directory_external_id', 'pickup-building-10')
            ->assertJsonPath('data.0.delivery.pickup.address.kladr_code', '4800000000100')
            ->assertJsonPath('data.0.delivery.pickup.timezone', 'Europe/Moscow')
            ->assertJsonCount(1, 'data');
    }

    public function test_direct_warehouse_pickup_without_store_exposes_warehouse_address(): void
    {
        $warehouse = Warehouse::create([
            'name' => 'Выдача на складе',
            'address' => 'Воронеж, Проезд Заводской, 8',
            'external_id' => 'WH-VRN',
            'source_type' => 'physical', 'stock_mode' => 'quantity',
            'is_active' => true, 'pickup_enabled' => true, 'latitude' => 51.66, 'longitude' => 39.2,
        ]);
        $product = Product::factory()->create(['backorder' => false]);
        $warehouse->productStocks()->create(['product_id' => $product->id, 'quantity' => 5]);
        $quote = app(WarehousePickup::class)->select($warehouse->id, null, [
            ['product_id' => $product->id, 'quantity' => 1],
        ], ['latitude' => 51.66, 'longitude' => 39.2]);
        $order = $this->createReleased([
            'delivery_type' => 'pickup',
            'fulfillment_snapshot' => $quote,
            'address_snapshot' => $quote['address'],
        ]);

        $this->requestList(['order_id' => $order->id])
            ->assertOk()
            ->assertJsonPath('data.0.delivery.type', 'pickup')
            ->assertJsonPath('data.0.delivery.address', null)
            ->assertJsonPath('data.0.delivery.pickup.store_id', null)
            ->assertJsonPath('data.0.delivery.pickup.point_name', 'Выдача на складе')
            ->assertJsonPath('data.0.delivery.pickup.address.text', 'Воронеж, Проезд Заводской, 8')
            ->assertJsonPath('data.0.delivery.pickup.address.directory_external_id', null);
    }

    public function test_delivery_has_customer_address_without_pickup_information(): void
    {
        $order = $this->createReleased([
            'delivery_type' => 'delivery',
            'address_snapshot' => 'Тамбов, улица Покупателя, 5',
            'fulfillment_snapshot' => [
                'warehouse_id' => 77,
                'warehouse_external_id' => 'WH-77',
                'address_directory' => [
                    'external_id' => 'buyer-building',
                    'label' => 'Тамбов, улица Покупателя, 5',
                    'kladr_code' => '6800000000050',
                ],
            ],
        ]);

        $this->requestList(['order_id' => $order->id])
            ->assertOk()
            ->assertJsonPath('data.0.delivery.type', 'delivery')
            ->assertJsonPath('data.0.delivery.pickup', null)
            ->assertJsonPath('data.0.delivery.address.text', 'Тамбов, улица Покупателя, 5')
            ->assertJsonPath('data.0.delivery.address.directory_external_id', 'buyer-building')
            ->assertJsonPath('data.0.fulfillment.warehouse_external_id', 'WH-77');
    }

    public function test_legacy_pickup_with_missing_address_never_invents_a_current_warehouse_address(): void
    {
        $order = $this->createReleased([
            'delivery_type' => 'pickup',
            'address_snapshot' => null,
            'fulfillment_snapshot' => ['mode' => 'pickup', 'warehouse_id' => 101],
        ]);
        $this->requestList(['order_id' => $order->id])
            ->assertOk()
            ->assertJsonPath('data.0.delivery.address', null)
            ->assertJsonPath('data.0.delivery.pickup.address', null)
            ->assertJsonPath('data.0.delivery.pickup.warehouse_id', 101)
            ->assertJsonPath('data.0.delivery.pickup.store_id', null);
    }


    public function test_exports_sealed_checkout_address_codes_details_and_customer_comment(): void
    {
        $order = $this->createReleased([
            'delivery_type' => 'delivery',
            'fulfillment_snapshot' => null,
            'address_snapshot' => 'Липецк, Советская, 13',
            'comment' => 'Позвонить за час',
        ]);
        $order->forceFill(['checkout_snapshot' => ['address' => [
            'directory_external_id' => 'saved-building-13',
            'kladr_code' => '480000010000013',
            'gar_guid' => 'saved-gar-guid',
            'apartment' => '5', 'entrance' => '2', 'floor' => 0,
            'intercom' => '5К', 'room' => null,
        ]]])->save();

        $this->requestList(['order_id' => $order->id])->assertOk()
            ->assertJsonPath('data.0.comment', 'Позвонить за час')
            ->assertJsonPath('data.0.delivery.address.text', 'Липецк, Советская, 13')
            ->assertJsonPath('data.0.delivery.address.directory_external_id', 'saved-building-13')
            ->assertJsonPath('data.0.delivery.address.kladr_code', '480000010000013')
            ->assertJsonPath('data.0.delivery.address.building_kladr_code', '480000010000013')
            ->assertJsonPath('data.0.delivery.address.gar_guid', 'saved-gar-guid')
            // MySQL JSON переупорядочивает ключи объектов. Проверяем точный
            // состав, значения и типы, не требуя порядка полей JSON-объекта.
            ->assertJsonCount(4, 'data.0.delivery.address.details')
            ->assertJsonPath('data.0.delivery.address.details.apartment', '5')
            ->assertJsonPath('data.0.delivery.address.details.entrance', '2')
            ->assertJsonPath('data.0.delivery.address.details.floor', 0)
            ->assertJsonPath('data.0.delivery.address.details.intercom', '5К');
    }

    public function test_fulfillment_address_remains_authoritative_over_checkout_fallback(): void
    {
        $order = $this->createReleased([
            'delivery_type' => 'delivery',
            'comment' => null,
            'fulfillment_snapshot' => ['address_directory' => [
                'external_id' => 'fulfillment-building', 'kladr_code' => '480000010000014',
                'gar_guid' => 'fulfillment-gar', 'details' => ['apartment' => '7'],
            ]],
        ]);
        $order->forceFill(['checkout_snapshot' => ['address' => [
            'directory_external_id' => 'other-building', 'kladr_code' => '480000010000013',
            'gar_guid' => 'other-gar', 'apartment' => '5',
        ]]])->save();

        $this->requestList(['order_id' => $order->id])->assertOk()
            ->assertJsonPath('data.0.comment', null)
            ->assertJsonPath('data.0.delivery.address.directory_external_id', 'fulfillment-building')
            ->assertJsonPath('data.0.delivery.address.kladr_code', '480000010000014')
            ->assertJsonPath('data.0.delivery.address.gar_guid', 'fulfillment-gar')
            ->assertJsonPath('data.0.delivery.address.details', ['apartment' => '7']);
    }

    public function test_legacy_line_uses_linked_sku_external_id_without_replacing_historical_data(): void
    {
        $order = $this->createReleased();
        $product = Product::factory()->create(['external_id' => '400614']);
        $item = OrderItem::create([
            'order_id' => $order->id, 'product_id' => $product->id,
            'quantity' => 1, 'price' => 116554, 'total' => 116554,
        ]);
        DB::table('order_items')->where('id', $item->id)->update([
            'display_snapshot' => null, 'name' => 'Название на момент заказа',
        ]);
        $product->update(['name' => 'Новое название', 'price' => 999]);
        $this->requestList(['order_id' => $order->id])->assertOk()
            ->assertJsonPath('data.0.items.0.product_external_id', '400614')
            ->assertJsonPath('data.0.items.0.display_source', 'legacy')
            ->assertJsonPath('data.0.items.0.name', 'Название на момент заказа')
            ->assertJsonPath('data.0.items.0.unit_price', '116554.00')
            ->assertJsonPath('data.0.items.0.colors', []);

        // A partially populated snapshot must not hide the linked SKU's 1C code.
        DB::table('order_items')->where('id', $item->id)->update([
            'display_snapshot' => json_encode(['article' => '', 'colors' => []]),
        ]);
        $this->requestList(['order_id' => $order->id])->assertOk()
            ->assertJsonPath('data.0.items.0.product_external_id', '400614');

        // A code already captured at checkout remains authoritative.
        DB::table('order_items')->where('id', $item->id)->update([
            'display_snapshot' => json_encode(['article' => 'original-1c-code']),
        ]);
        $this->requestList(['order_id' => $order->id])->assertOk()
            ->assertJsonPath('data.0.items.0.product_external_id', 'original-1c-code');
    }

}
