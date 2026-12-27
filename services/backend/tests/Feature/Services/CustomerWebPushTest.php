<?php

namespace Tests\Feature\Services;

use App\Models\CustomerNotificationDelivery;
use App\Models\CustomerPushSubscription;
use App\Models\Order\Order;
use App\Models\User;
use App\Services\CustomerNotifications\CustomerMailSender;
use App\Services\CustomerNotifications\Deliveries;
use App\Services\CustomerNotifications\OrderFacts;
use App\Services\CustomerNotifications\WebPush\Endpoint;
use App\Services\CustomerNotifications\WebPush\PushChannel;
use App\Services\CustomerNotifications\WebPush\PushTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Http;
use Minishlink\WebPush\VAPID;
use Tests\TestCase;

class CustomerWebPushTest extends TestCase
{
    protected function setUp(): void
    { parent::setUp(); Http::preventStrayRequests(); }

    private function enablePush(): void
    {
        Queue::fake();
        $keys = VAPID::createVapidKeys();
        config(['customer_notifications.web_push.enabled'=>true, 'customer_notifications.web_push.subject'=>'mailto:push@example.test',
            'customer_notifications.web_push.public_key'=>$keys['publicKey'], 'customer_notifications.web_push.private_key'=>$keys['privateKey']]);
    }

    private function data(string $name): array
    {
        return ['endpoint'=>'https://fcm.googleapis.com/fcm/send/'.$name, 'keys'=>['p256dh'=>VAPID::createVapidKeys()['publicKey'],
            'auth'=>rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=')]];
    }

    private function subscribe(User $user, string $name): string
    {
        return app(PushChannel::class)->subscribe($user->id, null, $this->data($name));
    }

    private function fact(Order $order): \App\Models\CustomerNotificationEvent
    {
        return DB::transaction(fn () => app(OrderFacts::class)->created($order));
    }

    public function test_default_off_and_legacy_channel_dedup_without_device(): void
    {
        Queue::fake();
        $user = User::factory()->create(['push_notifications'=>true]);
        $order = Order::factory()->create(['user_id'=>$user->id, 'contact_email'=>'test@example.test']);
        self::assertFalse(app(PushChannel::class)->enabled());
        $event = $this->fact($order);
        DB::transaction(function () use ($event, $order): void {
            app(Deliveries::class)->registerMail($event, $order);
            app(Deliveries::class)->registerMail($event, $order);
            app(Deliveries::class)->registerTelegram($event, str_repeat('a',64));
            app(Deliveries::class)->registerTelegram($event, str_repeat('a',64));
        });
        self::assertSame(2,$event->deliveries()->count());
        self::assertSame(2,$event->deliveries()->where('recipient_key','legacy')->count());
    }

    public function test_two_devices_only_future_facts_revocation_and_opaque_authorized_navigation(): void
    {
        $this->enablePush();
        $user=User::factory()->create(); $other=User::factory()->create();
        $order=Order::factory()->create(['user_id'=>$user->id, 'contact_email'=>'test@example.test']);
        $past=$this->fact($order);
        $one=$this->subscribe($user,'one'); $two=$this->subscribe($user,'two');
        self::assertSame(0,$this->fact($order)->deliveries()->count());
        self::assertSame(0,$past->deliveries()->count());
        self::assertTrue($user->fresh()->push_notifications);
        self::assertStringNotContainsString('https://fcm.googleapis.com',CustomerPushSubscription::first()->getRawOriginal('endpoint'));
        $next=Order::factory()->create(['user_id'=>$user->id]); $event=$this->fact($next);
        $this->fact($next);
        self::assertSame(2,$event->deliveries()->where('channel','web_push')->count());
        $fake=new class implements PushTransport {
            public array $sent=[];
            public function send(array $payload): string { $this->sent[]=$payload; return 'sent'; }
        };
        $this->app->instance(PushTransport::class,$fake);
        app(PushChannel::class)->revokeDevice($one);
        $sender=$this->createMock(CustomerMailSender::class);
        foreach ($event->deliveries as $row) { app(Deliveries::class)->process($row->id,$sender); app(Deliveries::class)->process($row->id,$sender); }
        self::assertCount(1,$fake->sent);
        self::assertSame(1,$event->deliveries()->where('state','sent')->count());
        self::assertSame(1,$event->deliveries()->where('state','skipped')->count());
        $payload=json_decode($fake->sent[0]['payload'],true);
        self::assertSame(['v','action'],array_keys($payload));
        self::assertSame('/orders/'.$next->id, app(PushChannel::class)->resolve($user->id,$two,$payload['action']));
        self::assertNull(app(PushChannel::class)->resolve($other->id,$two,$payload['action']));
        self::assertNull(app(PushChannel::class)->resolve($user->id,$one,$payload['action']));
        $next->update(['user_id'=>$other->id]);
        self::assertNull(app(PushChannel::class)->resolve($user->id,$two,$payload['action']));
        $otherOrder=Order::factory()->create(['user_id'=>$other->id]);
        self::assertSame(0,$this->fact($otherOrder)->deliveries()->count());
    }

    public function test_expired_and_ambiguous_never_repeat_and_new_generation_not_revoked_by_old(): void
    {
        $this->enablePush(); $user=User::factory()->create(); $token=$this->subscribe($user,'expired');
        $order=Order::factory()->create(['user_id'=>$user->id]); $event=$this->fact($order); $row=$event->deliveries()->sole();
        $fake=new class implements PushTransport {
            public int $calls=0; public string $result='uncertain';
            public function send(array $payload): string { ++$this->calls; return $this->result; }
        };
        $this->app->instance(PushTransport::class,$fake);
        $sender=$this->createMock(CustomerMailSender::class);
        app(Deliveries::class)->process($row->id,$sender);
        $this->travel(3)->minutes(); app(Deliveries::class)->process($row->id,$sender);
        self::assertSame('uncertain',$row->fresh()->state); self::assertSame(1,$fake->calls);
        $fake->result='expired'; $next=$this->fact(Order::factory()->create(['user_id'=>$user->id]))->deliveries()->sole();
        app(Deliveries::class)->process($next->id,$sender);
        self::assertSame('push_subscription_expired',$next->fresh()->reason); self::assertNull(app(PushChannel::class)->active($user->id,$token));
    }

    public function test_rotated_vapid_key_requires_fresh_explicit_consent(): void
    {
        $this->enablePush(); $user=User::factory()->create(); $token=$this->subscribe($user,'rotate');
        $old=CustomerPushSubscription::sole();
        $event=$this->fact(Order::factory()->create(['user_id'=>$user->id]));
        $this->enablePush(); // synthetic VAPID pair changed, no prior device consent is reused
        self::assertNull(app(PushChannel::class)->active($user->id,$token));
        self::assertSame(0,$this->fact(Order::factory()->create(['user_id'=>$user->id]))->deliveries()->count());
        $fake=$this->createMock(PushTransport::class); $fake->expects($this->never())->method('send');
        $this->app->instance(PushTransport::class,$fake);
        app(Deliveries::class)->process($event->deliveries()->sole()->id,$this->createMock(CustomerMailSender::class));
        self::assertSame('skipped',$event->deliveries()->sole()->state);
        app(PushChannel::class)->subscribe($user->id,$token,$this->data('rotate-new'));
        self::assertNotSame($old->generation,CustomerPushSubscription::sole()->generation);
    }

    public function test_unsupported_endpoints_and_keys_are_rejected_without_transport(): void
    {
        foreach (['http://fcm.googleapis.com/x','https://127.0.0.1/x','https://fcm.googleapis.com.evil.test/x','https://fcm.googleapis.com:444/x','https://user@fcm.googleapis.com/x','https://fcm.googleapis.com/x#fragment'] as $url) {
            self::assertNull(Endpoint::host($url));
        }
        self::assertSame('fcm.googleapis.com',Endpoint::host('https://fcm.googleapis.com/fcm/send/example'));
        self::assertFalse(Endpoint::base64url('not-a-key',16));
    }
}
