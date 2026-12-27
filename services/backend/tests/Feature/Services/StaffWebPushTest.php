<?php

namespace Tests\Feature\Services;

use App\Models\Order\Order;
use App\Models\StaffNotificationDelivery;
use App\Models\StaffPushSubscription;
use App\Models\User;
use App\Services\StaffNotifications\NewOrderEvent;
use App\Services\StaffNotifications\StaffNotifications;
use App\Services\StaffNotifications\StaffNotificationSubscriptions;
use App\Services\StaffNotifications\WebPush\StaffPushDevices;
use App\Services\StaffNotifications\WebPush\StaffPushActivation;
use App\Services\CustomerNotifications\WebPush\PushTransport;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Minishlink\WebPush\VAPID;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;

final class StaffWebPushTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $db=DB::connection();
        if (!app()->environment('testing') || !(($db->getDriverName()==='sqlite' && $db->getDatabaseName()===':memory:') ||
            ($db->getDriverName()==='mysql' && $db->getDatabaseName()==='activity_audit_ci' && in_array($db->getConfig('host'),['localhost','127.0.0.1'],true)))) {
            throw new \RuntimeException('Isolated test DB required.');
        }
        RefreshDatabaseState::$migrated=false;
        $this->artisan('migrate:fresh',['--force'=>true])->assertSuccessful();
        Queue::fake();
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        config(['app.url'=>'https://market.example.test','staff_notifications.mail_enabled'=>false]);
        $keys=VAPID::createVapidKeys();
        config(['staff_notifications.web_push.enabled'=>true,'staff_notifications.web_push.activation_id'=>'123e4567-e89b-42d3-a456-426614174001',
            'staff_notifications.web_push.subject'=>'mailto:push@example.test','staff_notifications.web_push.public_key'=>$keys['publicKey'],
            'staff_notifications.web_push.private_key'=>$keys['privateKey']]);
        Role::findOrCreate('editor','web');
        foreach (['view orders','update orders'] as $permission) Permission::findOrCreate($permission,'web');
    }

    private function recipient(): User
    {
        return User::factory()->create(['email_order_notifications'=>false])->assignRole('editor')->givePermissionTo(['view orders','update orders']);
    }

    private function device(User $user,string $name): string
    {
        return app(StaffPushDevices::class)->subscribe($user->id,null,['endpoint'=>'https://fcm.googleapis.com/fcm/send/'.$name,
            'keys'=>['p256dh'=>VAPID::createVapidKeys()['publicKey'],'auth'=>rtrim(strtr(base64_encode(random_bytes(16)),'+/','-_'),'=')]],'test-session',
            StaffPushDevices::scope($user->id,'test-session',(int)$user->fresh()->staff_push_consent_revision));
    }

    private function event()
    {
        // Actual database event clock must have advanced past explicit account and device consent.
        usleep(10000);
        $order=Order::factory()->create();
        $service=app(StaffNotifications::class);
        $event=$service->register(NewOrderEvent::CODE,(string)$order->id,['order_id'=>$order->id]);
        $service->processEvent($event->id);
        return $event;
    }

    public function test_two_devices_share_outbox_and_revoke_only_one(): void
    {
        $user=$this->recipient();
        $devices=app(StaffPushDevices::class);
        $first=$this->device($user,'staff-one');
        $this->device($user,'staff-two');
        $settings=app(StaffNotificationSubscriptions::class);
        $settings->setChannelEnabled($user,NewOrderEvent::CODE,'web_push',true,false);
        $event=$this->event();
        $rows=StaffNotificationDelivery::where('channel','web_push')->orderBy('id')->get();
        self::assertCount(2,$rows);
        self::assertNotSame($rows[0]->recipient_key,$rows[1]->recipient_key);
        self::assertSame(1,$user->notifications()->where('staff_event_id',$event->id)->count());
        $devices->revokeDevice($first);
        $this->mock(PushTransport::class)->shouldReceive('send')->once()->withArgs(function(array $data) {
            $this->assertSame('https://fcm.googleapis.com/fcm/send/staff-two',$data['endpoint']);
            $this->assertSame(StaffPushActivation::vapid(),$data['vapid']);
            $this->assertSame(['v','action'],array_keys(json_decode($data['payload'],true)));
            return true;
        })->andReturn('sent');
        foreach ($rows as $row) app(StaffNotifications::class)->processDelivery($row->id);
        self::assertSame(1,StaffNotificationDelivery::where('channel','web_push')->whereNotNull('sent_at')->count());
        self::assertSame(1,StaffPushSubscription::count());
    }

    public function test_channel_default_off_and_no_retroactive_consent(): void
    {
        $user=$this->recipient();
        $this->device($user,'staff-off');
        $this->event();
        self::assertSame(0,StaffNotificationDelivery::where('channel','web_push')->count());
        app(StaffNotificationSubscriptions::class)->setChannelEnabled($user,NewOrderEvent::CODE,'web_push',true,false);
        config(['staff_notifications.web_push.enabled'=>false]);
        $this->event();
        self::assertSame(0,StaffNotificationDelivery::where('channel','web_push')->count());
        self::assertSame(2,$user->notifications()->count());
    }
    public function test_permission_revoke_after_start_stops_transport(): void
    {
        $user=$this->recipient();
        $token=$this->device($user,'staff-late');
        app(StaffNotificationSubscriptions::class)->setChannelEnabled($user,NewOrderEvent::CODE,'web_push',true,false);
        $this->event();
        $row=StaffNotificationDelivery::where('channel','web_push')->sole();
        $service=app(StaffNotifications::class);
        $lease=$service->claimDelivery($row->id);
        $attempt=$service->beginDelivery($row->id,$lease);
        self::assertNotNull($attempt);
        $user->revokePermissionTo('view orders');
        $this->mock(PushTransport::class)->shouldReceive('send')->never();
        try {
            $attempt['channel']->send($attempt['recipient'],$attempt['message'],$attempt['key']);
            $this->fail('Revoked permission was accepted.');
        } catch (\App\Services\StaffNotifications\SuppressedDelivery $failure) {
            self::assertTrue($service->finishDelivery($row->id,$lease,$failure));
        }
        self::assertNotNull($row->fresh()->skipped_at);
    }

    public function test_authenticated_action_requires_exact_staff_device_and_current_policy(): void
    {
        $user=$this->recipient();
        $token=$this->device($user,'staff-link');
        $other=$this->device($user,'staff-other');
        app(StaffNotificationSubscriptions::class)->setChannelEnabled($user,NewOrderEvent::CODE,'web_push',true,false);
        $this->event();
        $key=StaffPushDevices::recipientKey(app(StaffPushDevices::class)->active($user->id,$token));
        $row=StaffNotificationDelivery::where('channel','web_push')->where('recipient_key',$key)->sole();
        $service=app(StaffNotifications::class);
        $attempt=$service->beginDelivery($row->id,$service->claimDelivery($row->id));
        $action=json_decode($attempt['message']['payload'],true)['action'];
        $this->actingAs($user,'web')->withCredentials();
        $this->withCookie(StaffPushDevices::COOKIE,$other)->postJson('/office/staff-notifications/push/resolve',['action'=>$action])->assertNotFound();
        $this->withCookie(StaffPushDevices::COOKIE,$token)->postJson('/office/staff-notifications/push/resolve',['action'=>$action])->assertOk()->assertJsonStructure(['web_path']);
        $user->revokePermissionTo('view orders');
        $this->postJson('/office/staff-notifications/push/resolve',['action'=>$action])->assertStatus(403);
    }

    public function test_unknown_transport_result_is_quarantined_without_automatic_resend(): void
    {
        $user=$this->recipient();
        $this->device($user,'staff-unknown');
        app(StaffNotificationSubscriptions::class)->setChannelEnabled($user,NewOrderEvent::CODE,'web_push',true,false);
        $this->event();
        $row=StaffNotificationDelivery::where('channel','web_push')->sole();
        $this->mock(PushTransport::class)->shouldReceive('send')->once()->andReturn('uncertain');
        $service=app(StaffNotifications::class);
        $service->processDelivery($row->id);
        $service->processDelivery($row->id);
        self::assertNotNull($row->fresh()->uncertain_at);
        self::assertNull($row->fresh()->sent_at);
    }

    public function test_explicit_session_enrollment_revoke_and_staff_account_boundary(): void
    {
        $user=$this->recipient();
        $this->getJson('/office/staff-notifications/push')->assertUnauthorized();
        $this->actingAs($user,'web')->withCredentials();
        $status=$this->getJson('/office/staff-notifications/push')->assertOk()->assertJsonPath('subscribed',false);
        self::assertTrue($status->headers->hasCacheControlDirective('no-store'));
        $this->withCookie(config('session.cookie'),$status->getCookie(config('session.cookie'))->getValue());
        $input=['owner_id'=>$user->id,'scope'=>$status->json('scope'),'endpoint'=>'https://fcm.googleapis.com/fcm/send/staff-session',
            'keys'=>['p256dh'=>VAPID::createVapidKeys()['publicKey'],'auth'=>rtrim(strtr(base64_encode(random_bytes(16)),'+/','-_'),'=')]];
        $created=$this->postJson('/office/staff-notifications/push',$input)->assertOk();
        $cookie=$created->getCookie(StaffPushDevices::COOKIE,decrypt:true);
        self::assertTrue($cookie->isSecure());
        self::assertTrue($cookie->isHttpOnly());
        $this->withCookie(StaffPushDevices::COOKIE,$cookie->getValue());
        $this->getJson('/office/staff-notifications/push')->assertOk()->assertJsonPath('subscribed',true);
        $this->deleteJson('/office/staff-notifications/push',['owner_id'=>$user->id,'scope'=>$input['scope'],'all'=>true])->assertOk();
        self::assertSame(0,StaffPushSubscription::count());
        $this->postJson('/office/staff-notifications/push',$input)->assertStatus(409);
        $status=$this->getJson('/office/staff-notifications/push')->assertOk();
        $input['scope']=$status->json('scope');
        $created=$this->postJson('/office/staff-notifications/push',$input)->assertOk();
        $this->withCookie(StaffPushDevices::COOKIE,$created->getCookie(StaffPushDevices::COOKIE,decrypt:true)->getValue());
        $this->post('/office/logout')->assertRedirect();
        self::assertSame(0,StaffPushSubscription::count());
    }

    public function test_historical_staff_core_rollback_reapply_includes_current_push_schema(): void
    {
        $user=$this->recipient();
        $migration=require database_path('migrations/2026_12_21_130000_create_staff_notification_core.php');
        $leases=require database_path('migrations/2026_12_21_130200_add_staff_notification_delivery_leases.php');
        $activation=require database_path('migrations/2026_12_22_130100_add_staff_mail_activation_to_events.php');
        $watermarks=require database_path('migrations/2026_12_22_130200_add_staff_subscription_watermarks.php');
        $reasons=require database_path('migrations/2026_12_22_150000_add_staff_notification_diagnostic_reasons.php');
        $push=require database_path('migrations/2026_12_27_020000_add_staff_web_push.php');
        $push->down(); $reasons->down(); $watermarks->down(); $activation->down(); $leases->down(); $migration->down();
        $migration->up(); $leases->up();
        $id=DB::table('staff_notification_events')->insertGetId(['event_key'=>'legacy:staff-push','type'=>'order.created','payload'=>'{}','available_at'=>now()]);
        $activation->up(); $watermarks->up(); $reasons->up(); $push->up();
        self::assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('staff_notification_events','web_push_activation_id'));
        self::assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('staff_notification_deliveries','recipient_key'));
        self::assertNull(DB::table('staff_notification_events')->where('id',$id)->value('web_push_activation_id'));
        self::assertNotNull($user->fresh());
        $this->device($user,'staff-restored');
        app(StaffNotificationSubscriptions::class)->setChannelEnabled($user,NewOrderEvent::CODE,'web_push',true,false);
        $event=$this->event();
        self::assertNotNull($event->fresh()->processed_at);
        self::assertSame(1,StaffNotificationDelivery::where('channel','web_push')->count());
    }

}
