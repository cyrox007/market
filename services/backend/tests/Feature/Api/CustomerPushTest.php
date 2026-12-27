<?php

namespace Tests\Feature\Api;

use App\Models\CustomerPushSubscription;
use App\Models\User;
use App\Services\CustomerNotifications\WebPush\PushChannel;
use Illuminate\Support\Facades\Http;
use Minishlink\WebPush\VAPID;
use Tests\TestCase;

class CustomerPushTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp(); Http::preventStrayRequests();
        $keys=VAPID::createVapidKeys();
        config(['customer_notifications.web_push.enabled'=>true,'customer_notifications.web_push.subject'=>'mailto:push@example.test',
            'customer_notifications.web_push.public_key'=>$keys['publicKey'],'customer_notifications.web_push.private_key'=>$keys['privateKey']]);
        $this->withCredentials();
    }

    private function login(User $user): void
    {
        $response=$this->postJson('/api/v1/auth/login',['email'=>$user->email,'password'=>'test-password'])->assertOk();
        $cookie=$response->getCookie(config('session.cookie'), false);
        $this->withUnencryptedCookie(config('session.cookie'),$cookie->getValue());
    }

    private function subscription(User $user, string $scope, string $name): array
    {
        return ['owner_id'=>$user->id,'scope'=>$scope,'endpoint'=>'https://fcm.googleapis.com/fcm/send/'.$name,
            'keys'=>['p256dh'=>VAPID::createVapidKeys()['publicKey'], 'auth'=>rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=')]];
    }

    public function test_session_and_explicit_device_consent_logout_account_switch_and_global_off(): void
    {
        $one=User::factory()->create(['password'=>bcrypt('test-password'), 'email_order_notifications'=>false]);
        $two=User::factory()->create(['password'=>bcrypt('test-password')]);
        $this->getJson('/api/v1/notifications/push')->assertUnauthorized();
        $this->login($one);
        $status=$this->getJson('/api/v1/notifications/push')->assertOk()->assertJsonPath('subscribed',false)->assertJsonPath('account_enabled',false);
        self::assertTrue($status->headers->hasCacheControlDirective('no-store'));
        $input=$this->subscription($one,$status->json('scope'),'device-one');
        $response=$this->postJson('/api/v1/notifications/push',$input)->assertOk()->assertExactJson(['subscribed'=>true]);
        $cookie=$response->getCookie(PushChannel::COOKIE);
        self::assertTrue($cookie->isHttpOnly()); self::assertTrue($cookie->isSecure());
        $this->withCookie(PushChannel::COOKIE,$cookie->getValue());
        $this->getJson('/api/v1/notifications/push')->assertOk()->assertJsonPath('subscribed',true);
        self::assertFalse($one->fresh()->email_order_notifications);
        $this->postJson('/api/v1/notifications/push',$input)->assertOk();
        self::assertSame(1,CustomerPushSubscription::count());
        $this->putJson('/api/v1/auth/notification-settings',['email_order_notifications'=>true])->assertOk()->assertJsonPath('settings.push_notifications',true);
        self::assertSame(1,CustomerPushSubscription::count());
        $this->login($two);
        self::assertSame(0,CustomerPushSubscription::count());
        $this->postJson('/api/v1/notifications/push',$input)->assertStatus(409);
        $status=$this->getJson('/api/v1/notifications/push')->assertOk()->assertJsonPath('subscribed',false);
        $response=$this->postJson('/api/v1/notifications/push',$this->subscription($two,$status->json('scope'),'device-two'))->assertOk();
        $this->withCookie(PushChannel::COOKIE,$response->getCookie(PushChannel::COOKIE)->getValue());
        $this->postJson('/api/v1/auth/logout')->assertOk();
        self::assertSame(0,CustomerPushSubscription::count());
        $this->login($two);
        $status=$this->getJson('/api/v1/notifications/push')->assertOk()->assertJsonPath('subscribed',false);
        $this->postJson('/api/v1/notifications/push',$this->subscription($two,$status->json('scope'),'device-three'))->assertOk();
        $stale=$this->subscription($two,$status->json('scope'),'device-four');
        $this->putJson('/api/v1/auth/notification-settings',['push_notifications'=>false])->assertOk()->assertJsonPath('settings.push_notifications',false);
        // Respect the actual shared 10/minute device API throttle.
        $this->travel(61)->seconds();
        $this->postJson('/api/v1/notifications/push',$stale)->assertStatus(409);
        self::assertSame(0,CustomerPushSubscription::count());
    }

    public function test_bearer_only_cannot_subscribe_and_master_flag_alone_never_creates_device(): void
    {
        $user=User::factory()->create(['push_notifications'=>true]);
        $this->withToken($user->createToken('test')->plainTextToken)->getJson('/api/v1/notifications/push')->assertForbidden();
        self::assertSame(0,CustomerPushSubscription::count());
    }
}
