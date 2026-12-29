<?php

namespace Tests\Feature\Api;

use App\Models\Order\Order;
use App\Models\User;
use App\Services\Integration\OneCOrdersAccessTokens;
use App\Services\Integration\OneCTestOrders;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class OneCTestOrdersTest extends TestCase
{
    private const ROOT = '/api/v1/integration/1c/test/orders';
    private const DELIVERY = 'TEST-1C-20261229-001';
    private const PICKUP = 'TEST-1C-20261229-002';

    private function token(array $abilities): string
    {
        return app(OneCOrdersAccessTokens::class)->issue('Synthetic 1C', null, [], User::factory()->create()->id, null, $abilities)['token'];
    }

    private function read(string $token, array $filters = [])
    {
        return $this->withHeader('X-1C-Orders-Token', $token)->getJson(self::ROOT.($filters ? '?'.http_build_query($filters) : ''));
    }

    private function ack(string $token, array $numbers, string $stage)
    {
        return $this->withHeader('X-1C-Orders-Token', $token)->postJson(self::ROOT.'/status', ['order_numbers' => $numbers, 'acknowledgement' => $stage]);
    }

    public function test_disabled_by_default_and_distinct_scopes_cannot_cross_real_or_test_routes(): void
    {
        $read = $this->token([OneCOrdersAccessTokens::TEST_READ_ABILITY]);
        $write = $this->token([OneCOrdersAccessTokens::TEST_WRITE_ABILITY]);
        $real = $this->token([OneCOrdersAccessTokens::READ_ABILITY, OneCOrdersAccessTokens::WRITE_STATUS_ABILITY]);
        $this->read($read)->assertNotFound();
        $this->ack($write, [self::DELIVERY], 'order')->assertNotFound();
        config(['onec_test_orders.enabled' => true, 'onec_order_status_write.enabled' => true,
            'onec_orders_read.enabled' => true, 'onec_orders_read.token' => 'legacy-test-token-longer-than-32-chars']);
        $this->read($real)->assertUnauthorized();
        $this->ack($real, [self::DELIVERY], 'order')->assertUnauthorized();
        $this->read('legacy-test-token-longer-than-32-chars')->assertUnauthorized();
        $this->read($write)->assertUnauthorized();
        $this->ack($read, [self::DELIVERY], 'order')->assertUnauthorized();
        $this->withHeader('X-1C-Orders-Token', $read)->getJson('/api/v1/integration/1c/orders')->assertUnauthorized();
        $this->withHeader('X-1C-Orders-Token', $write)->postJson('/api/v1/integration/1c/orders/status',
            ['order_numbers' => ['ORD20261229000001'], 'acknowledgement' => 'order'])->assertUnauthorized();
        $this->withHeader('X-1C-Orders-Token', $read)->getJson('/api/v1/integration/1c/products')->assertUnauthorized();
        $actor = User::factory()->create();
        $tokens = app(OneCOrdersAccessTokens::class);
        $issued = $tokens->issue('Dedicated test', null, [], $actor->id, null, OneCOrdersAccessTokens::TEST_ABILITIES);
        try {
            $tokens->updateAbilities($issued['id'], [OneCOrdersAccessTokens::READ_ABILITY], $actor->id);
            $this->fail('A distributed test secret must never become a live credential.');
        } catch (ValidationException $failure) {
            $this->assertArrayHasKey('editingAbilities', $failure->errors());
        }
        $this->assertNull($tokens->authenticate($issued['token'], null, OneCOrdersAccessTokens::READ_ABILITY));
        $this->assertNotNull($tokens->authenticate($issued['token'], null, OneCOrdersAccessTokens::TEST_READ_ABILITY));
        $this->expectException(ValidationException::class);
        $this->token([OneCOrdersAccessTokens::READ_ABILITY, OneCOrdersAccessTokens::TEST_WRITE_ABILITY]);
    }

    public function test_exact_two_synthetic_orders_and_pagination_use_full_old_api_shape(): void
    {
        config(['onec_test_orders.enabled' => true]);
        $read = $this->token([OneCOrdersAccessTokens::TEST_READ_ABILITY]);
        $response = $this->read($read)->assertOk()->assertHeader('X-1C-Test-Mode', '1')
            ->assertJsonPath('meta.test_mode', true)->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.number', self::DELIVERY)->assertJsonPath('data.1.number', self::PICKUP)
            ->assertJsonPath('data.0.is_test', true)->assertJsonPath('data.1.is_test', true)
            ->assertJsonPath('data.0.delivery.type', 'delivery')->assertJsonPath('data.0.delivery.pickup', null)
            ->assertJsonPath('data.1.delivery.type', 'pickup')->assertJsonPath('data.1.delivery.address', null)
            ->assertJsonPath('data.1.delivery.pickup.warehouse_id', 3)
            ->assertJsonPath('data.1.delivery.pickup.warehouse_external_id', 'Ту00001');
        foreach ($response->json('data') as $row) {
            $this->assertSame(3, $row['fulfillment']['warehouse_allocations'][0]['warehouse_id']);
            $this->assertSame('Ту00001', $row['fulfillment']['warehouse_external_id']);
            $this->assertSame(37873, $row['items'][0]['product_id']);
            $this->assertSame('TEST00001', $row['items'][0]['product_external_id']);
            $this->assertSame('QA-SBER-2-B7C4', $row['items'][0]['sku']);
            $pickup = $row['delivery']['type'] === 'pickup';
            $this->assertSame($pickup ? '2.00' : '3.00', $row['payment']['transactions'][0]['amount_paid']);
            $this->assertSame($pickup ? '2.00' : '3.00', $row['amounts']['total']);
            $this->assertSame($pickup ? '0.00' : '1.00', $row['amounts']['delivery_total']);
            $this->assertSame($pickup ? 200 : 300, $row['fiscal_receipts'][0]['amount_minor']);
            $this->assertNotNull($row['payment']['transactions'][0]['bank_paid_at']);
            $this->assertNotNull($row['fiscal_receipts'][0]['receipt_number_in_shift']);
            $this->assertNotNull($row['fiscal_receipts'][0]['shift_number']);
            $this->assertNull($row['fiscal_receipts'][0]['receipt_url']);
        }
        $first = $this->read($read, ['limit' => 1])->assertOk()->assertJsonCount(1, 'data');
        $this->read($read, ['limit' => 1, 'after_id' => $first->json('meta.next_after_id'),
            'snapshot_max_id' => $first->json('meta.snapshot_max_id')])->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.number', self::PICKUP);
        $this->read($read, ['delivery_type' => 'pickup'])->assertOk()->assertJsonCount(1, 'data');
        $this->read($read, ['order_id' => 15])->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_acknowledgements_are_atomic_idempotent_and_never_touch_working_orders(): void
    {
        config(['onec_test_orders.enabled' => true, 'onec_order_status_write.enabled' => true]);
        $test = $this->token(OneCOrdersAccessTokens::TEST_ABILITIES);
        $real = $this->token([OneCOrdersAccessTokens::READ_ABILITY, OneCOrdersAccessTokens::WRITE_STATUS_ABILITY]);
        $order = Order::factory()->create(['status' => 'assembling', 'cooling_until' => now()->subHours(2)]);
        Queue::fake();
        Http::preventStrayRequests()->fake();
        $history = $order->statusHistory()->count();
        $tables = ['orders', 'payments', 'fiscal_receipts', 'sber_fiscal_documents'];
        $counts = collect($tables)->mapWithKeys(fn ($table) => [$table => DB::table($table)->count()]);
        $this->ack($test, [self::DELIVERY, self::PICKUP], 'payment')->assertConflict();
        $this->ack($test, [self::DELIVERY, 'TEST-1C-20261229-003'], 'order')->assertNotFound();
        $this->ack($test, [self::DELIVERY, $order->number], 'order')->assertUnprocessable();
        $this->ack($test, [self::DELIVERY], 'order')->assertOk()->assertJsonPath('data.marked_count', 1)
            ->assertJsonPath('data.orders.0.payment_exported_to_1c', false);
        $this->ack($test, [self::DELIVERY, self::PICKUP], 'payment')->assertConflict();
        $this->read($test)->assertOk()->assertJsonCount(2, 'data');
        $this->ack($test, [self::DELIVERY], 'order')->assertOk()->assertJsonPath('data.already_exported_count', 1);
        $this->ack($test, [self::DELIVERY], 'payment')->assertOk()->assertJsonPath('data.marked_count', 1);
        $this->read($test)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.number', self::PICKUP);
        $this->read($test, ['number' => self::DELIVERY])->assertOk()->assertJsonPath('data.0.exported_to_1c', true)
            ->assertJsonPath('data.0.payment_exported_to_1c', true);
        $this->ack($test, [self::DELIVERY], 'payment')->assertOk()->assertJsonPath('data.already_exported_count', 1);
        $this->ack($test, [self::PICKUP], 'order')->assertOk();
        $this->ack($test, [self::PICKUP], 'payment')->assertOk();
        $this->read($test)->assertOk()->assertJsonCount(0, 'data');
        $this->withHeader('X-1C-Orders-Token', $real)->getJson('/api/v1/integration/1c/orders')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.number', $order->number);
        $this->withHeader('X-1C-Orders-Token', $real)->postJson('/api/v1/integration/1c/orders/status',
            ['order_numbers' => [self::DELIVERY], 'acknowledgement' => 'order'])->assertUnprocessable();
        $this->assertFalse($order->fresh()->exported_to_1c);
        $this->assertSame($history, $order->statusHistory()->count());
        foreach ($counts as $table => $count) {
            $this->assertDatabaseCount($table, $count);
        }
        $this->assertDatabaseCount(OneCTestOrders::TABLE, 2);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }
}
