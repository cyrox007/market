<?php

namespace Tests\Feature\Api;

use App\Models\Order\Order;
use App\Models\Settings\PublicAuthSettings;
use App\Models\User;
use App\Services\CustomerNotifications\OrderFacts;
use App\Services\NativePilot\CustomerSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class NativeAndroidPilotTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp(); Http::preventStrayRequests(); Mail::fake(); Queue::fake();
    }

    private function login(User $user): string
    {
        $response = $this->postJson('/api/v1/native-pilot/login', ['email'=>$user->email,'password'=>'password'])->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        self::assertEmpty($response->headers->getCookies());
        return $response->json('token');
    }

    public function test_default_off_and_credentials_are_customer_verified_only(): void
    {
        $user = User::factory()->create();
        $this->postJson('/api/v1/native-pilot/login', ['email'=>$user->email,'password'=>'password'])->assertNotFound();
        config(['native_pilot.enabled'=>true]);
        $this->postJson('/api/v1/native-pilot/login', ['email'=>$user->email,'password'=>'wrong'])->assertUnprocessable();
        $unverified=User::factory()->unverified()->create();
        $this->postJson('/api/v1/native-pilot/login', ['email'=>$unverified->email,'password'=>'password'])->assertUnprocessable();
        $staff=User::factory()->create(); $staff->assignRole(Role::create(['name'=>'manager','guard_name'=>'web']));
        $this->postJson('/api/v1/native-pilot/login', ['email'=>$staff->email,'password'=>'password'])->assertUnprocessable();
        PublicAuthSettings::current()->update(['login_enabled'=>false]);
        $this->postJson('/api/v1/native-pilot/login', ['email'=>$user->email,'password'=>'password'])->assertForbidden();
        $this->postJson('http://non-loopback.example.test/api/v1/native-pilot/login', ['email'=>$user->email,'password'=>'password'])->assertForbidden();
        self::assertSame(0, PersonalAccessToken::query()->count());
        Mail::assertNothingSent();
    }

    public function test_real_routes_owner_scope_logout_and_no_legacy_token_leak(): void
    {
        config(['native_pilot.enabled'=>true]);
        $owner=User::factory()->create(); $other=User::factory()->create();
        $own=Order::factory()->create(['user_id'=>$owner->id]); $foreign=Order::factory()->create(['user_id'=>$other->id]);
        $guest=Order::factory()->create(['user_id'=>null,'contact_email'=>$owner->email]);
        DB::transaction(function () use ($own,$foreign): void { app(OrderFacts::class)->created($own); app(OrderFacts::class)->created($foreign); });
        $token=$this->login($owner); $native=PersonalAccessToken::findToken($token);
        self::assertSame([CustomerSession::ABILITY],$native->abilities); self::assertNotNull($native->expires_at);
        self::assertSame(CustomerSession::name($owner->fresh()),$native->name); // Actual HTTP issuer uses loaded DB defaults.
        $headers=['Authorization'=>'Bearer '.$token];
        $this->getJson('/api/v1/native-pilot/me',$headers)->assertOk()->assertJsonPath('user.id',$owner->id);
        $this->getJson('/api/v1/native-pilot/orders',$headers)->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.id',$own->id);
        $detail=$this->getJson('/api/v1/native-pilot/orders/'.$own->id,$headers)->assertOk()->assertJsonPath('order.id',$own->id);
        self::assertArrayNotHasKey('gateway_client_config',$detail->json()); self::assertArrayNotHasKey('contact_email',$detail->json('order'));
        $this->getJson('/api/v1/native-pilot/orders/'.$foreign->id,$headers)->assertNotFound();
        $this->getJson('/api/v1/native-pilot/orders/'.$guest->id,$headers)->assertNotFound();
        $event=$this->getJson('/api/v1/native-pilot/notifications',$headers)->assertOk()->assertJsonCount(1,'data')->json('data.0.id');
        $this->getJson('/api/v1/native-pilot/notifications/summary',$headers)->assertOk()->assertJsonPath('unread_count',1);
        $this->putJson('/api/v1/native-pilot/notifications/'.$event.'/read',['read'=>true],$headers)->assertOk()->assertJsonPath('unread_count',0);
        $this->putJson('/api/v1/native-pilot/notifications/999999999/read',['read'=>true],$headers)->assertNotFound();
        $this->getJson('/api/v1/native-pilot/me',array_merge($headers,['Cookie'=>'session=synthetic']))->assertUnauthorized();
        $this->putJson('/api/v1/native-pilot/settings',['email_order_notifications'=>false],$headers)->assertOk()->assertJsonPath('settings.email_order_notifications',false);
        $this->putJson('/api/v1/native-pilot/settings',['email_order_notifications'=>true,'push_notifications'=>true],$headers)->assertUnprocessable();
        self::assertFalse((bool)$owner->fresh()->email_order_notifications);
        foreach (['/api/v1/auth/me','/api/v1/orders','/api/v1/notifications','/api/v1/addresses'] as $path) $this->getJson($path,$headers)->assertUnauthorized();
        $this->postJson('/api/v1/orders/'.$own->id.'/cancel',[],$headers)->assertUnauthorized();
        // Optional-auth guest order access must not recognize the native credential.
        $this->getJson('/api/v1/order-access/'.$own->id)->assertForbidden();
        $this->getJson('/api/v1/order-access/'.$own->id,$headers)->assertForbidden();
        $anonymous=$this->getJson('/api/v1/categories/tree')->assertOk()->json();
        $this->getJson('/api/v1/categories/tree',$headers)->assertOk()->assertExactJson($anonymous);
        $general=$owner->createToken('existing')->plainTextToken;
        $this->getJson('/api/v1/native-pilot/me',['Authorization'=>'Bearer '.$general])->assertUnauthorized();
        $second=$this->login($owner);
        $this->postJson('/api/v1/native-pilot/logout',[],$headers)->assertOk();
        self::assertNull(PersonalAccessToken::findToken($token)); self::assertNotNull(PersonalAccessToken::findToken($second)); self::assertNotNull(PersonalAccessToken::findToken($general));
        $this->getJson('/api/v1/native-pilot/me',$headers)->assertUnauthorized();
        $this->getJson('/api/v1/native-pilot/me',['Authorization'=>'Bearer '.$second])->assertOk();
        Mail::assertNothingSent();
    }

    public function test_expiration_password_role_revoke_and_disable(): void
    {
        config(['native_pilot.enabled'=>true]);
        $owner=User::factory()->create(); $general=$owner->createToken('existing')->plainTextToken;
        $token=$this->login($owner); PersonalAccessToken::findToken($token)->update(['expires_at'=>now()->subSecond()]);
        $this->getJson('/api/v1/native-pilot/me',['Authorization'=>'Bearer '.$token])->assertUnauthorized();
        $token=$this->login($owner); $owner->update(['password'=>'changed-password']);
        self::assertNull(PersonalAccessToken::findToken($token)); self::assertNotNull(PersonalAccessToken::findToken($general));
        $owner->update(['password'=>'password']); $token=$this->login($owner);
        $role=Role::create(['name'=>'manager','guard_name'=>'web']); $owner->assignRole($role); $owner->removeRole($role);
        self::assertNull(PersonalAccessToken::findToken($token)); self::assertNotNull(PersonalAccessToken::findToken($general));
        $token=$this->login($owner); $owner->forceFill(['email_verified_at'=>null])->save();
        self::assertNull(PersonalAccessToken::findToken($token));
        $owner->forceFill(['email_verified_at'=>now()])->save();
        $token=$this->login($owner); config(['native_pilot.enabled'=>false]);
        $this->getJson('/api/v1/native-pilot/me',['Authorization'=>'Bearer '.$token])->assertNotFound();
        $this->getJson('/api/v1/notifications',['Authorization'=>'Bearer '.$token])->assertUnauthorized();
        $owner->delete(); self::assertNull(PersonalAccessToken::findToken($token));
        Mail::assertNothingSent();
    }
}
