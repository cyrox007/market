<?php

namespace Tests\Feature\Services;

use App\Jobs\SendPromotionalMail;
use App\Models\CustomerNotificationEvent;
use App\Models\Mail\MailEvent;
use App\Models\Mail\MailEventTemplate;
use App\Models\Newsletter\NewsletterSubscriber;
use App\Models\User;
use App\Services\Mail\MailEventService;
use App\Services\Newsletter\GuestConsent;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class GuestMarketingConsentTest extends TestCase
{
    public function test_checkout_consent_requires_confirmation_and_cannot_override_account(): void
    {
        Http::preventStrayRequests(); Queue::fake(); Mail::fake();
        $consent = app(GuestConsent::class);
        $consent->request('guest@example.test', 'checkout');
        $subscriber = NewsletterSubscriber::where('email', 'guest@example.test')->firstOrFail();
        $this->assertSame('checkout', $subscriber->consent_source);
        $this->assertFalse($subscriber->is_active);
        $this->assertNotNull($subscriber->consent_requested_at);
        $nonce = $subscriber->confirmation_id;
        $consent->request('guest@example.test', 'checkout');
        $this->assertSame($nonce, $subscriber->fresh()->confirmation_id);
        $this->assertTrue($consent->confirm($nonce));
        $this->assertTrue($subscriber->fresh()->is_active);
        $this->assertFalse($consent->confirm($nonce));
        $user = User::factory()->create(['email' => 'account@example.test', 'email_promotions' => false]);
        $consent->request($user->email, 'checkout');
        $this->assertFalse($user->fresh()->email_promotions);
        $this->assertNull(NewsletterSubscriber::where('email', $user->email)->value('confirmation_id'));
    }

    private function confirmedGuest(string $email): NewsletterSubscriber
    {
        Http::preventStrayRequests(); Queue::fake(); Mail::fake();
        $consent = app(GuestConsent::class); $consent->request($email, 'checkout');
        $subscriber = NewsletterSubscriber::where('email', $email)->firstOrFail();
        $this->assertTrue($consent->confirm($subscriber->confirmation_id));
        return $subscriber->fresh();
    }

    private function verifiedRegistration(string $email, ?bool $choice): User
    {
        config(['registration.enabled' => true, 'registration.privacy_version' => 'p1', 'registration.terms_version' => 't1',
            'cache.stores.redis' => ['driver' => 'array', 'serialize' => false]]);
        app('cache')->forgetDriver('redis');
        \Illuminate\Support\Facades\Bus::fake([\App\Jobs\SendRegistrationCode::class]);
        $id = $this->postJson('/api/v1/auth/register/start', ['email' => $email, 'password' => 'synthetic-password',
            'password_confirmation' => 'synthetic-password', 'accept_privacy' => true, 'accept_terms' => true])->assertOk()->json('registration_id');
        $job = \Illuminate\Support\Facades\Bus::dispatched(\App\Jobs\SendRegistrationCode::class)->sole();
        $code = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($job->encryptedPayload), true)['code'];
        $this->postJson('/api/v1/auth/register/verify', ['registration_id' => $id, 'code' => $code])->assertOk()->assertJsonPath('verified', true);
        $data = ['registration_id' => $id, 'first_name' => 'Тест', 'last_name' => 'Покупатель', 'phone' => '+79001234567'];
        if ($choice !== null) { $data['email_promotions'] = $choice; }
        $this->postJson('/api/v1/auth/register', $data)->assertCreated();
        $user = User::where('email', $email)->firstOrFail();
        $this->assertNotNull($user->email_verified_at);
        $this->postJson('/api/v1/auth/logout')->assertOk();
        $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'synthetic-password'])->assertOk();
        return $user->fresh();
    }

    private function allowsPromotion(User $user): bool
    {
        $event = MailEvent::factory()->create(['category'=>'promotion', 'code'=>'promo.choice', 'is_active'=>true]);
        return app(\App\Services\Mail\MailDeliveryPolicy::class)->deliver($event->code, $user->email, fn () => true);
    }

    public function test_verified_registration_omitting_choice_preserves_evidence_but_never_activates_account_marketing(): void
    {
        $guest = $this->confirmedGuest('omitted@example.test');
        $user = $this->verifiedRegistration($guest->email, null);
        $this->assertFalse($user->email_promotions);
        $this->assertTrue($guest->fresh()->is_active);
        $this->assertEquals($guest->consent_confirmed_at, $guest->fresh()->consent_confirmed_at);
        $this->assertFalse($this->allowsPromotion($user));
        $this->getJson('/api/v1/auth/notification-settings')->assertOk()->assertJsonPath('settings.email_promotions', false);
        $this->putJson('/api/v1/auth/notification-settings', ['email_promotions' => false])->assertOk();
        $this->assertFalse($guest->fresh()->is_active);
        $this->assertEquals($guest->consent_confirmed_at, $guest->fresh()->consent_confirmed_at);
    }

    public function test_verified_registration_explicit_opt_in_reuses_one_confirmed_contact_without_duplicate(): void
    {
        $guest = $this->confirmedGuest('yes@example.test');
        $user = $this->verifiedRegistration($guest->email, true);
        $this->assertTrue($user->email_promotions);
        $this->assertTrue($guest->fresh()->is_active);
        $this->assertEquals($guest->consent_confirmed_at, $guest->fresh()->consent_confirmed_at);
        $this->assertTrue($user->registration_consents['marketing_email']['accepted']);
        $this->assertSame(1, NewsletterSubscriber::where('email', $user->email)->count());
        $this->assertTrue($this->allowsPromotion($user));
    }

    public function test_verified_registration_explicit_opt_out_keeps_proof_and_suppresses_marketing(): void
    {
        $guest = $this->confirmedGuest('no@example.test');
        $user = $this->verifiedRegistration($guest->email, false);
        $this->assertFalse($user->email_promotions);
        $this->assertFalse($guest->fresh()->is_active);
        $this->assertEquals($guest->consent_confirmed_at, $guest->fresh()->consent_confirmed_at);
        $this->assertFalse($user->registration_consents['marketing_email']['accepted']);
        $this->assertFalse($this->allowsPromotion($user));
    }

    public function test_unverified_legacy_registration_cannot_transfer_or_erase_confirmed_guest_consent(): void
    {
        $guest = $this->confirmedGuest('legacy-guest@example.test');
        config(['registration.enabled' => false]);
        $this->postJson('/api/v1/auth/register', ['email' => $guest->email, 'name' => 'Тест Покупатель', 'phone' => '+79001234567',
            'password' => 'synthetic-password', 'password_confirmation' => 'synthetic-password', 'email_promotions' => true])->assertCreated();
        $user = User::where('email', $guest->email)->firstOrFail();
        $this->assertNull($user->email_verified_at);
        $this->assertFalse($user->email_promotions);
        $this->assertTrue($guest->fresh()->is_active);
        $this->assertFalse($this->allowsPromotion($user));
        $this->putJson('/api/v1/auth/notification-settings', ['email_promotions' => true])->assertUnprocessable();
        $this->putJson('/api/v1/auth/notification-settings', ['email_promotions' => false])->assertOk();
        $this->assertTrue($guest->fresh()->is_active);
        $this->assertEquals($guest->consent_confirmed_at, $guest->fresh()->consent_confirmed_at);
    }

    public function test_successful_existing_campaign_writes_one_owner_notification_without_order(): void
    {
        Http::preventStrayRequests(); Mail::fake();
        $user = User::factory()->create(['email_promotions' => true]);
        $subscriber = NewsletterSubscriber::where('email', $user->email)->firstOrFail();
        $event = MailEvent::factory()->create(['category'=>'promotion', 'code'=>'promo.test', 'is_active'=>true]);
        MailEventTemplate::factory()->create(['mail_event_id'=>$event->id, 'is_active'=>true, 'is_default'=>true]);
        $job = new SendPromotionalMail($event->id, $subscriber->id);
        $job->handle(app(MailEventService::class)); $job->handle(app(MailEventService::class));
        $this->assertSame(1, CustomerNotificationEvent::visibleTo($user->id)->where('type', 'promotion.offer')->count());
        $this->assertSame(0, CustomerNotificationEvent::visibleTo(User::factory()->create()->id)->count());
    }
}
