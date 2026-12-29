<?php

namespace Tests\Feature\Api;

use App\Events\OrderStatusChanged;
use App\Jobs\Integration\SyncOrderTo1CJob;
use App\Models\Order\Order;
use App\Models\User;
use App\Services\Integration\OneCOrdersAccessTokens;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OneCOrderStatusUpdateTest extends TestCase
{
    private string $writeToken;
    private string $readToken;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'onec_order_status_write.enabled' => true,
        ]);
        Mail::fake();

        $user = User::factory()->create();
        $tokens = app(OneCOrdersAccessTokens::class);
        $this->writeToken = $tokens->issue(
            '1C write', null, [], $user->id, null, [OneCOrdersAccessTokens::WRITE_STATUS_ABILITY]
        )['token'];
        $this->readToken = $tokens->issue('1C read', null, [], $user->id)['token'];
    }

    private function order(array $fields = []): Order
    {
        return Order::factory()->create(array_replace([
            'status' => 'assembling',
            'cooling_until' => now()->subHours(2),
            'payment_method' => null,
            'delivery_type' => 'delivery',
        ], $fields));
    }

    private function send(array $numbers, array $fields = [], ?string $token = null)
    {
        return $this->withHeader('X-1C-Orders-Token', $token ?? $this->writeToken)
            ->postJson('/api/v1/integration/1c/orders/status', array_replace([
                'order_numbers' => $numbers,
            ], $fields));
    }

    public function test_disabled_read_only_and_legacy_credentials_cannot_write(): void
    {
        $order = $this->order();
        config(['onec_order_status_write.enabled' => false]);
        $this->send([$order->number])->assertForbidden();

        config([
            'onec_order_status_write.enabled' => true,
            'onec_orders_read.enabled' => true,
            'onec_orders_read.token' => 'legacy-static-read-token-with-over-thirty-two-chars',
        ]);
        $this->send([$order->number], [], $this->readToken)->assertUnauthorized();
        $this->send([$order->number], [], 'legacy-static-read-token-with-over-thirty-two-chars')->assertUnauthorized();
        $this->withHeader('X-1C-Orders-Token', '')
            ->postJson('/api/v1/integration/1c/orders/status', [])->assertUnauthorized();
        $this->assertSame('assembling', $order->fresh()->status);
        $this->assertFalse($order->fresh()->exported_to_1c);
    }

    public static function accessMatrix(): iterable
    {
        $abilities = OneCOrdersAccessTokens::ABILITIES;
        for ($bits = 0; $bits < 8; $bits++) {
            $grants = [];
            foreach ($abilities as $i => $ability) {
                if ($bits & (1 << $i)) {
                    $grants[] = $ability;
                }
            }

            yield $bits === 0 ? 'no token' : implode('+', $grants) => [
                $grants, (bool) ($bits & 1), (bool) ($bits & 2), (bool) ($bits & 4),
            ];
        }
    }

    #[DataProvider('accessMatrix')]
    public function test_scope_matrix_at_the_three_real_routes(array $grants, bool $orders, bool $products, bool $write): void
    {
        config(['onec_orders_read.enabled' => false]);
        Queue::fake();
        $order = $this->order();
        $headers = [];
        if ($grants !== []) {
            $actor = User::factory()->create();
            $token = app(OneCOrdersAccessTokens::class)->issue('Matrix', null, [], $actor->id, null, $grants);
            $headers['X-1C-Orders-Token'] = $token['token'];
        }
        foreach (['orders' => $orders, 'products' => $products] as $route => $allowed) {
            $response = $this->getJson('/api/v1/integration/1c/'.$route, $headers)
                ->assertStatus($allowed ? 200 : 401);
            $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        }
        $this->postJson('/api/v1/integration/1c/orders/status', [
            'order_numbers' => [$order->number],
        ], $headers)->assertStatus($write ? 200 : 401);
        $this->assertSame($write, $order->fresh()->exported_to_1c);
        $this->assertSame('assembling', $order->fresh()->status);
    }

    public function test_write_scope_cannot_read_orders(): void
    {
        $this->order();
        $this->withHeader('X-1C-Orders-Token', $this->writeToken)
            ->getJson('/api/v1/integration/1c/orders')->assertUnauthorized();
    }

    public function test_batch_marks_only_the_flag_and_replay_is_idempotent(): void
    {
        config(['activity_audit.enabled' => true, 'services.integration_1c.enabled' => true]);
        $first = $this->order();
        $second = $this->order(['status' => 'assembled']);
        $before = DB::table('orders')->whereIn('id', [$first->id, $second->id])->orderBy('id')->get();
        Queue::fake();
        Event::fake([OrderStatusChanged::class]);
        $historyCount = DB::table('order_status_history')->count();
        $auditCount = DB::table('activity_audit_events')->where('event_type', 'order.updated')->count();
        $numbers = [$second->number, $first->number];
        $this->send($numbers)->assertOk()
            ->assertJsonPath('data.marked_count', 2)
            ->assertJsonPath('data.already_exported_count', 0)
            ->assertJsonPath('data.orders', [
                ['number' => $second->number, 'exported_to_1c' => true],
                ['number' => $first->number, 'exported_to_1c' => true],
            ]);
        $this->send($numbers)->assertOk()
            ->assertJsonPath('data.marked_count', 0)
            ->assertJsonPath('data.already_exported_count', 2);
        $after = DB::table('orders')->whereIn('id', [$first->id, $second->id])->orderBy('id')->get();
        foreach ($after as $index => $row) {
            $this->assertTrue((bool) $row->exported_to_1c);
            $prior = (array) $before[$index];
            $current = (array) $row;
            unset($prior['exported_to_1c'], $current['exported_to_1c']);
            $this->assertSame($prior, $current);
        }
        $this->assertSame($historyCount, DB::table('order_status_history')->count());
        $this->assertSame($auditCount, DB::table('activity_audit_events')->where('event_type', 'order.updated')->count());
        $this->assertDatabaseCount('onec_order_status_update_events', 0);
        Queue::assertNotPushed(SyncOrderTo1CJob::class);
        Event::assertNotDispatched(OrderStatusChanged::class);
        Mail::assertNothingSent();
    }

    public function test_mixed_retry_marks_only_new_orders_and_read_filters_acknowledgement(): void
    {
        $first = $this->order();
        $second = $this->order();
        $this->send([$first->number])->assertOk()->assertJsonPath('data.marked_count', 1);
        $this->withHeader('X-1C-Orders-Token', $this->readToken)
            ->getJson('/api/v1/integration/1c/orders?exported_to_1c=false')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.number', $second->number)
            ->assertJsonPath('data.0.exported_to_1c', false);
        $this->send([$first->number, $second->number])->assertOk()
            ->assertJsonPath('data.marked_count', 1)->assertJsonPath('data.already_exported_count', 1);
        $this->withHeader('X-1C-Orders-Token', $this->readToken)
            ->getJson('/api/v1/integration/1c/orders?exported_to_1c=true')
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.exported_to_1c', true);
    }

    public function test_two_stages_pending_feed_and_idempotent_payment_ack_without_business_changes(): void
    {
        $first = $this->order(['payment_method' => 'cash']);
        $second = $this->order(['payment_method' => 'card_sberbank', 'delivery_type' => 'pickup']);
        $method = \App\Models\Payment\PaymentMethod::firstOrCreate(['code' => 'card_sberbank'], ['name' => 'Синтетическая карта', 'gateway' => 'sberbank_acquiring', 'is_active' => true, 'is_enabled' => true]);
        $paid = \Illuminate\Database\Eloquent\Model::withoutEvents(fn () => $second->payments()->create(['payment_method_id' => $method->id, 'currency' => 'RUB', 'amount' => $second->total, 'amount_paid' => $second->total, 'status' => 'paid']));
        $paidBefore = (array) DB::table('payments')->where('id', $paid->id)->first();
        $hidden = $this->order(['status' => 'manager_processing']);
        $before = (array) DB::table('orders')->where('id', $first->id)->first();
        $history = DB::table('order_status_history')->count();
        $payments = DB::table('payments')->count();
        $fences = DB::table('onec_order_stock_fences')->count();
        Queue::fake(); Event::fake([OrderStatusChanged::class]);
        $read = fn (string $query) => $this->withHeader('X-1C-Orders-Token', $this->readToken)
            ->getJson('/api/v1/integration/1c/orders?'.$query);
        $read('payment_exported_to_1c=false')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.exported_to_1c', false)->assertJsonPath('data.0.payment_exported_to_1c', false);
        $read('')->assertOk()->assertJsonCount(2, 'data');
        $read('payment_exported_to_1c=invalid')->assertUnprocessable()->assertJsonValidationErrors('payment_exported_to_1c');
        $this->send([$first->number], ['acknowledgement' => 'payment'])->assertConflict();
        $this->assertFalse($first->fresh()->exported_to_1c);
        $this->assertFalse($first->fresh()->payment_exported_to_1c);
        $this->send([$first->number], ['acknowledgement' => 'order'])->assertOk()
            ->assertJsonPath('data.orders.0.exported_to_1c', true)
            ->assertJsonPath('data.orders.0.payment_exported_to_1c', false);
        $read('payment_exported_to_1c=false')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.exported_to_1c', true)->assertJsonPath('data.0.payment.is_paid', false);
        $read('')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.number', $first->number);
        $read('exported_to_1c=false')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.number', $second->number);
        $this->send([$first->number, $second->number], ['acknowledgement' => 'payment'])->assertConflict();
        $this->assertFalse($first->fresh()->payment_exported_to_1c);
        $this->send([$first->number], ['acknowledgement' => 'payment'])->assertOk()
            ->assertJsonPath('data.marked_count', 1)->assertJsonPath('data.orders.0.exported_to_1c', true)
            ->assertJsonPath('data.orders.0.payment_exported_to_1c', true);
        $this->send([$first->number], ['acknowledgement' => 'payment'])->assertOk()
            ->assertJsonPath('data.marked_count', 0)->assertJsonPath('data.already_exported_count', 1);
        $this->send([$first->number], ['acknowledgement' => 'order'])->assertOk()
            ->assertJsonPath('data.orders.0.payment_exported_to_1c', true)->assertJsonPath('data.marked_count', 0);
        $read('payment_exported_to_1c=false')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.number', $second->number);
        $read('payment_exported_to_1c=true')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.number', $first->number)->assertJsonPath('data.0.payment.is_paid', false);
        $read('exported_to_1c=true&payment_exported_to_1c=false')->assertOk()->assertJsonCount(0, 'data');
        $this->send([$hidden->number], ['acknowledgement' => 'order'])->assertConflict();
        $this->send([$second->number], ['acknowledgement' => 'order'])->assertOk();
        $this->send([$second->number], ['acknowledgement' => 'payment'])->assertOk();
        $read('payment_exported_to_1c=false')->assertOk()->assertJsonCount(0, 'data');
        $read('')->assertOk()->assertJsonCount(0, 'data');
        $read('payment_exported_to_1c=true&order_id='.$second->id)->assertOk()->assertJsonPath('data.0.payment.is_paid', true);
        $this->assertSame($paidBefore, (array) DB::table('payments')->where('id', $paid->id)->first());
        $after = (array) DB::table('orders')->where('id', $first->id)->first();
        unset($before['exported_to_1c'], $before['payment_exported_to_1c'], $after['exported_to_1c'], $after['payment_exported_to_1c']);
        $this->assertSame($before, $after);
        $this->assertSame($history, DB::table('order_status_history')->count());
        $this->assertSame($payments, DB::table('payments')->count());
        $this->assertSame($fences, DB::table('onec_order_stock_fences')->count());
        Queue::assertNotPushed(SyncOrderTo1CJob::class);
        Event::assertNotDispatched(OrderStatusChanged::class);
        Mail::assertNothingSent();
        // Once complete, replay stays idempotent even if later state is not eligible.
        DB::table('orders')->where('id', $first->id)->update(['status' => 'cancelled']);
        $this->send([$first->number], ['acknowledgement' => 'payment'])->assertOk()->assertJsonPath('data.marked_count', 0);
    }

    public function test_second_stage_uses_same_acl_validation_and_eligibility_and_rolls_back_batch(): void
    {
        $first = $this->order(); $second = $this->order();
        $this->send([$first->number, $second->number])->assertOk();
        $this->send([$first->number], ['acknowledgement' => 'payment'], $this->readToken)->assertUnauthorized();
        config(['onec_order_status_write.enabled' => false]);
        $this->send([$first->number], ['acknowledgement' => 'payment'])->assertForbidden();
        config(['onec_order_status_write.enabled' => true]);
        foreach (['reset', '', null, true, ['payment']] as $value) {
            $this->send([$first->number], ['acknowledgement' => $value])->assertUnprocessable();
        }
        $this->send([$first->number], ['payment_exported_to_1c' => true])->assertUnprocessable();
        $this->send([$first->number, 'ORD19000101000001'], ['acknowledgement' => 'payment'])->assertNotFound();
        DB::table('orders')->where('id', $second->id)->update(['status' => 'manager_processing']);
        $this->send([$first->number, $second->number], ['acknowledgement' => 'payment'])->assertConflict();
        $this->assertFalse($first->fresh()->payment_exported_to_1c);
        $this->assertFalse($second->fresh()->payment_exported_to_1c);
        DB::table('orders')->where('id', $second->id)->update(['status' => 'assembling']);
        DB::listen(static function ($query): void {
            if (preg_match('/^update\s+[`"]?orders/i', $query->sql) && str_contains($query->sql, 'payment_exported_to_1c')) {
                throw new \RuntimeException('Injected second phase write failure');
            }
        });
        $this->send([$first->number, $second->number], ['acknowledgement' => 'payment'])->assertStatus(500);
        $this->assertFalse($first->fresh()->payment_exported_to_1c);
        $this->assertFalse($second->fresh()->payment_exported_to_1c);
        $this->assertTrue($first->fresh()->exported_to_1c);
    }

    public function test_legacy_unknown_payment_ack_is_not_replayed_without_explicit_reconciliation(): void
    {
        $historical = $this->order();
        DB::table('orders')->where('id', $historical->id)->update(['exported_to_1c' => true, 'payment_exported_to_1c' => null]);
        $this->withHeader('X-1C-Orders-Token', $this->readToken)
            ->getJson('/api/v1/integration/1c/orders?payment_exported_to_1c=false')->assertOk()->assertJsonCount(0, 'data');
        $this->withHeader('X-1C-Orders-Token', $this->readToken)
            ->getJson('/api/v1/integration/1c/orders?payment_exported_to_1c=unknown')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.number', $historical->number)->assertJsonPath('data.0.payment_exported_to_1c', null);
        $this->send([$historical->number])->assertOk()->assertJsonPath('data.marked_count', 0);
        $this->assertNull($historical->fresh()->payment_exported_to_1c);
        $this->send([$historical->number], ['acknowledgement' => 'payment'])->assertOk()
            ->assertJsonPath('data.orders.0.payment_exported_to_1c', true);
    }

    public function test_invalid_missing_or_ineligible_number_rejects_the_whole_batch(): void
    {
        $released = $this->order();
        $cooling = $this->order(['status' => 'manager_processing', 'cooling_until' => now()->addHour()]);
        $manager = $this->order(['status' => 'manager_processing']);
        $legacy = $this->order(['cooling_until' => null]);
        $cancelledEarly = $this->order(['status' => 'cancelled']);
        $cancelledEarly->statusHistory()->create(['status' => 'cancelled', 'created_at' => now()->subHours(3)]);
        foreach ([$cooling, $manager, $legacy, $cancelledEarly] as $hidden) {
            $this->send([$released->number, $hidden->number])->assertStatus(409);
            $this->assertFalse($released->fresh()->exported_to_1c);
            $this->assertFalse($hidden->fresh()->exported_to_1c);
        }
        $this->send([$released->number, 'ORD19000101000001'])->assertNotFound();
        $this->assertFalse($released->fresh()->exported_to_1c);
        $this->send([$released->number, 'invalid'])->assertUnprocessable()
            ->assertJsonValidationErrors('order_numbers.1');
        $this->assertFalse($released->fresh()->exported_to_1c);
    }

    public function test_cancellation_after_release_and_repeat_after_status_change(): void
    {
        $cancelled = $this->order(['status' => 'cancelled']);
        $cancelled->statusHistory()->create(['status' => 'assembling', 'created_at' => now()->subHour()]);
        $this->send([$cancelled->number])->assertOk()->assertJsonPath('data.marked_count', 1);
        $this->assertSame('cancelled', $cancelled->fresh()->status);
        $order = $this->order();
        $this->send([$order->number])->assertOk();
        // Повтор подтверждения не зависит от дальнейшего состояния заказа.
        DB::table('orders')->where('id', $order->id)->update(['status' => 'cancelled']);
        $this->send([$order->number])->assertOk()->assertJsonPath('data.already_exported_count', 1);
        $this->assertSame('cancelled', $order->fresh()->status);
    }

    public function test_validates_list_codes_duplicates_limits_and_rejects_old_status_contract(): void
    {
        $order = $this->order();
        $this->send([])->assertUnprocessable()->assertJsonValidationErrors('order_numbers');
        $this->send([$order->number, $order->number])->assertUnprocessable();
        $this->send([2])->assertUnprocessable();
        $this->send(['first' => $order->number])->assertUnprocessable()->assertJsonValidationErrors('order_numbers');
        $this->send(array_map(fn ($n) => 'ORD19000101'.str_pad((string) $n, 6, '0', STR_PAD_LEFT), range(1, 101)))
            ->assertUnprocessable()->assertJsonValidationErrors('order_numbers');
        $this->send([$order->number], ['status' => 'assembled'])->assertUnprocessable();
        $this->send([$order->number], ['exported_to_1c' => false])->assertUnprocessable();
        $this->withHeader('X-1C-Orders-Token', $this->writeToken)
            ->postJson('/api/v1/integration/1c/orders/'.$order->id.'/status', [
                'event_id' => (string) Str::uuid(), 'expected_status' => 'assembling', 'status' => 'assembled',
            ])->assertNotFound();
        $this->assertFalse($order->fresh()->exported_to_1c);
        $this->assertSame('assembling', $order->fresh()->status);
    }

    public function test_batch_accepts_exactly_one_hundred_unique_order_numbers(): void
    {
        $orders = Order::factory()->count(100)->create([
            'status' => 'assembling', 'cooling_until' => now()->subHours(2), 'payment_method' => null,
        ]);
        $numbers = $orders->pluck('number')->all();
        $this->send($numbers)->assertOk()->assertJsonCount(100, 'data.orders')
            ->assertJsonPath('data.marked_count', 100)->assertJsonPath('data.already_exported_count', 0);
        $this->assertSame(100, Order::query()->whereIn('number', $numbers)->where('exported_to_1c', true)->count());
    }

    public function test_revoked_write_token_stops_working(): void
    {
        $order = $this->order();
        $row = DB::table('onec_orders_access_tokens')
            ->where('token_hash', hash('sha256', $this->writeToken))->first();
        app(OneCOrdersAccessTokens::class)->revoke((int) $row->id, User::factory()->create()->id);
        $this->send([$order->number])->assertUnauthorized();
        $this->assertFalse($order->fresh()->exported_to_1c);
    }

    public function test_failure_after_update_rolls_back_the_entire_batch(): void
    {
        $first = $this->order();
        $second = $this->order();
        DB::listen(function ($query): void {
            if (preg_match('/^update\s+[`"]?orders/i', $query->sql) && str_contains($query->sql, 'exported_to_1c')) {
                throw new \RuntimeException('Injected batch write failure');
            }
        });
        $this->send([$first->number, $second->number])->assertStatus(500);
        $this->assertFalse($first->fresh()->exported_to_1c);
        $this->assertFalse($second->fresh()->exported_to_1c);
    }

    public function test_machine_routes_have_no_request_throttle(): void
    {
        $order = $this->order();
        $response = $this->send([$order->number])->assertOk();
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        foreach (app('router')->getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/v1/integration/1c/')) {
                foreach (app('router')->gatherRouteMiddleware($route) as $middleware) {
                    $this->assertStringNotContainsString('ThrottleRequests', $middleware);
                }
            }
        }
        $this->withHeader('X-1C-Orders-Token', $this->readToken)
            ->getJson('/api/v1/integration/1c/orders')->assertOk();
    }
}
