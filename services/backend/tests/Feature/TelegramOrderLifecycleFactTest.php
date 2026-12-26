<?php

namespace Tests\Feature;

use App\Models\CustomerNotificationDelivery;
use App\Models\CustomerNotificationEvent;
use App\Models\Order\Order;
use App\Models\TelegramDialogue;
use App\Services\CustomerNotifications\CustomerMailSender;
use App\Services\CustomerNotifications\Deliveries;
use App\Services\Telegram\TelegramOrderChannel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class TelegramOrderLifecycleFactTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        Queue::fake(); Mail::fake();
        config(['telegram.enabled' => true, 'customer_notifications.telegram_enabled' => true,
            'telegram.bots.test' => ['id' => 999123, 'token' => '999123:synthetic_token_not_real_abcdefghijklmnop', 'secret' => 'synthetic_webhook_secret_never_real_xyz']]);
    }

    private function fixture(): array
    {
        $order = Order::factory()->create(['source' => 'telegram', 'guest_checkout' => true, 'user_id' => null, 'status' => 'assembling']);
        $dialogue = TelegramDialogue::create(['bot_id' => 999123, 'profile' => 'test', 'chat_id' => 456789, 'revision' => 1, 'last_update_id' => 1, 'stage' => 'catalog']);
        $channel = app(TelegramOrderChannel::class);
        DB::transaction(function () use ($order, $dialogue, $channel): void {
            $channel->bind($order, $dialogue);
            self::assertTrue($channel->optIn($dialogue));
        });
        return [$order, $dialogue];
    }

    /** Exact persisted event contract from #312, whose producer is on a separate branch. */
    private function notice(Order $order, string $type, string $source, ?string $before = null, ?string $after = null): CustomerNotificationDelivery
    {
        return DB::transaction(function () use ($order, $type, $source, $before, $after) {
            $locked = Order::lockForUpdate()->findOrFail($order->id);
            $channel = app(TelegramOrderChannel::class);
            $subject = $channel->lockedSubjectForOrder($locked);
            $event = CustomerNotificationEvent::create(['event_key' => $type.':'.$order->id.':'.$source,
                'type' => $type, 'schema_version' => 1, 'order_id' => $order->id, 'owner_id' => null,
                'title' => 'Synthetic fact', 'body' => 'Synthetic fact.', 'old_status' => $before, 'new_status' => $after, 'occurred_at' => now()]);
            $channel->register($event, $subject);
            $channel->register($event, $subject);
            return $event->deliveries()->where('channel', 'telegram')->sole();
        });
    }

    private function process(CustomerNotificationDelivery $notice): void
    {
        $sender = $this->createMock(CustomerMailSender::class);
        $sender->expects($this->never())->method('prepare');
        $sender->expects($this->never())->method('send');
        app(Deliveries::class)->process($notice->id, $sender);
        app(Deliveries::class)->process($notice->id, $sender);
    }

    public function test_standalone_facts_with_no_status_transition_are_delivered_once(): void
    {
        [$order] = $this->fixture();
        $request = $order->cancellationRequest()->create(['status' => 'new', 'reason' => 'Synthetic']);
        $paid = $this->notice($order, 'order.paid', 'full');
        $refund = $this->notice($order, 'order.refund_confirmed', '1');
        $received = $this->notice($order, 'order.cancellation_requested', (string) $request->id);
        foreach ([$paid, $refund, $received] as $delivery) {
            $this->process($delivery);
            self::assertSame('sent', $delivery->fresh()->state);
            self::assertSame(1, (int) $delivery->fresh()->attempts);
        }
        $request->update(['status' => 'resolved']);
        $reviewed = $this->notice($order, 'order.cancellation_reviewed', (string) $request->id);
        $this->process($reviewed);
        self::assertSame('sent', $reviewed->fresh()->state);
        self::assertSame('assembling', $order->fresh()->status);
        Http::assertSentCount(4);
        self::assertSame(4, CustomerNotificationDelivery::where('channel', 'telegram')->count());
        Mail::assertNothingSent();
    }

    public function test_stale_status_and_request_and_malformed_or_unknown_fact_are_not_delivered(): void
    {
        [$order] = $this->fixture();
        $request = $order->cancellationRequest()->create(['status' => 'new', 'reason' => 'Synthetic']);
        $pending = $this->notice($order, 'order.cancellation_requested', (string) $request->id);
        $request->update(['status' => 'resolved']);
        $bad = [$pending,
            $this->notice($order, 'order.assembled', 'old', 'assembling', 'assembled'),
            $this->notice($order, 'order.paid', 'bad', 'accepted', 'assembling'),
            $this->notice($order, 'order.unknown', 'bad'),
            $this->notice($order, 'order.unknown', 'transition', 'accepted', 'assembling'),
            $this->notice($order, 'order.assembled', 'bad', null, null),
        ];
        foreach ($bad as $delivery) {
            $this->process($delivery);
            self::assertSame('skipped', $delivery->fresh()->state);
        }
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_lifecycle_fact_obeys_current_consent_generation(): void
    {
        [$order, $dialogue] = $this->fixture();
        $old = $this->notice($order, 'order.paid', 'full');
        $channel = app(TelegramOrderChannel::class);
        DB::transaction(function () use ($channel, $dialogue): void {
            $channel->optOut($dialogue);
            self::assertTrue($channel->optIn($dialogue));
        });
        $this->process($old);
        self::assertSame('skipped', $old->fresh()->state);
        $fresh = $this->notice($order, 'order.refund_confirmed', '2');
        $this->process($fresh);
        self::assertSame('sent', $fresh->fresh()->state);
        Http::assertSentCount(1);
        Mail::assertNothingSent();
    }
}
