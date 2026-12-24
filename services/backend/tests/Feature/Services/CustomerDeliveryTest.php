<?php

namespace Tests\Feature\Services;

use App\Models\CustomerNotificationDelivery;
use App\Models\CustomerNotificationEvent;
use App\Models\Order\Order;
use App\Services\CustomerNotifications\ConfirmedNotSent;
use App\Services\CustomerNotifications\CustomerMailSender;
use App\Services\CustomerNotifications\Deliveries;
use App\Services\CustomerNotifications\OrderFacts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CustomerDeliveryTest extends TestCase
{
    private function fixture(): CustomerNotificationDelivery
    {
        Http::preventStrayRequests();
        Queue::fake();
        $order = Order::factory()->create(['contact_email' => 'customer@example.test']);
        return DB::transaction(function () use ($order) {
            $event = app(OrderFacts::class)->created($order);
            $delivery = app(Deliveries::class)->registerMail($event, $order);
            $this->assertSame($delivery->id, app(Deliveries::class)->registerMail($event, $order)->id);
            return $delivery;
        });
    }

    public function test_duplicate_worker_and_temporary_failure(): void
    {
        $row = $this->fixture();
        $sender = new class implements CustomerMailSender {
            public int $calls = 0;
            public function prepare(CustomerNotificationEvent $event, Order $order): ?object { return new \stdClass; }
            public function send(object $prepared): void {
                if (++$this->calls === 1) { throw new ConfirmedNotSent; }
            }
        };
        $deliveries = app(Deliveries::class);
        $deliveries->process($row->id, $sender);
        $this->assertSame('pending', $row->fresh()->state);
        $deliveries->process($row->id, $sender);
        $this->assertSame(1, $sender->calls);
        $this->travel(31)->seconds();
        $deliveries->process($row->id, $sender);
        $deliveries->process($row->id, $sender);
        $this->assertSame(2, $sender->calls);
        $this->assertSame('sent', $row->fresh()->state);
        $this->assertSame(2, $row->fresh()->attempts);
    }

    public function test_expired_started_lease_is_not_replayed(): void
    {
        $row = $this->fixture();
        $row->update(['state' => 'processing', 'attempt_started_at' => now()->subMinutes(3), 'lease_until' => now()->subMinute()]);
        $sender = $this->createMock(CustomerMailSender::class);
        $sender->expects($this->never())->method('prepare');
        $sender->expects($this->never())->method('send');
        app(Deliveries::class)->process($row->id, $sender);
        $this->assertSame('uncertain', $row->fresh()->state);
    }

    public function test_ambiguous_transport_result_never_retries(): void
    {
        $row = $this->fixture();
        $sender = $this->createMock(CustomerMailSender::class);
        $sender->expects($this->once())->method('prepare')->willReturn(new \stdClass);
        $sender->expects($this->once())->method('send')->willThrowException(new \RuntimeException('synthetic'));
        app(Deliveries::class)->process($row->id, $sender);
        $this->travel(5)->minutes();
        app(Deliveries::class)->process($row->id, $sender);
        $this->assertSame('uncertain', $row->fresh()->state);
    }
}
