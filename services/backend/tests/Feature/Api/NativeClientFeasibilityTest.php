<?php

namespace Tests\Feature\Api;

use App\Models\Order\Order;
use App\Models\User;
use App\Services\CustomerNotifications\OrderFacts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Read-only contract evidence: no new production native login, token or device endpoint. */
final class NativeClientFeasibilityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp(); Http::preventStrayRequests(); Mail::fake(); Queue::fake();
    }

    private function fixture(): array
    {
        $owner=User::factory()->create(['email'=>'mobile-owner@example.test']);
        $other=User::factory()->create(['email'=>'mobile-other@example.test']);
        $own=Order::factory()->create(['user_id'=>$owner->id,'contact_email'=>$owner->email]);
        $foreign=Order::factory()->create(['user_id'=>$other->id,'contact_email'=>$other->email]);
        DB::transaction(function () use ($own,$foreign): void {
            app(OrderFacts::class)->created($own); app(OrderFacts::class)->created($foreign);
        });
        return [$owner,$other,$own,$foreign];
    }

    public function test_existing_web_session_contract_and_ownership_not_native_token_login(): void
    {
        [$owner,$other,$own,$foreign]=$this->fixture();
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
        $login=$this->postJson('/api/v1/auth/login',['email'=>$owner->email,'password'=>'password'])->assertOk()->assertJsonPath('user.id',$owner->id);
        self::assertArrayNotHasKey('token',$login->json()); self::assertArrayNotHasKey('access_token',$login->json());
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.id',$owner->id);
        $this->getJson('/api/v1/auth/notification-settings')->assertOk()->assertJsonStructure(['settings'=>['email_order_notifications','push_notifications']]);
        $this->getJson('/api/v1/notifications')->assertOk()->assertJsonCount(1,'data');
        $this->getJson('/api/v1/orders/'.$own->id)->assertOk();
        $this->getJson('/api/v1/orders/'.$foreign->id)->assertForbidden();
        $this->postJson('/api/v1/auth/logout')->assertOk();
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->getJson('/api/v1/notifications')->assertUnauthorized();
        $this->getJson('/api/v1/orders/'.$own->id)->assertUnauthorized();
        $this->postJson('/api/v1/auth/login',['email'=>$other->email,'password'=>'password'])->assertOk()->assertJsonPath('user.id',$other->id);
        $this->getJson('/api/v1/orders/'.$own->id)->assertForbidden();
        $this->getJson('/api/v1/notifications')->assertOk()->assertJsonCount(1,'data'); Mail::assertNothingSent();
    }

    public function test_current_internal_sanctum_fixture_is_not_a_complete_native_auth_contract(): void
    {
        [$owner,$other,$own,$foreign]=$this->fixture();
        // Synthetic internal test token only; there is no public token issuance endpoint in this task.
        $token=$owner->createToken('synthetic-native-contract',['*'],now()->addMinutes(10));
        $this->withToken($token->plainTextToken);
        $this->getJson('/api/v1/notifications')->assertOk()->assertJsonCount(1,'data');
        $this->getJson('/api/v1/orders/'.$foreign->id)->assertForbidden();
        // These controllers intentionally use the web guard; record the actual gap instead of changing it.
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user',null);
        $this->getJson('/api/v1/auth/notification-settings')->assertUnauthorized();
        $this->postJson('/api/v1/auth/logout')->assertOk();
        self::assertTrue($owner->tokens()->whereKey($token->accessToken->id)->exists());
        // A proper native logout/revocation API is a separate, owner-approved prerequisite.
        $token->accessToken->delete();
        $this->getJson('/api/v1/notifications')->assertUnauthorized();
        $expired=$owner->createToken('synthetic-expired',['*'],now()->subMinute());
        $this->withToken($expired->plainTextToken)->getJson('/api/v1/notifications')->assertUnauthorized();
        $expired->accessToken->delete(); Mail::assertNothingSent();
    }
}
