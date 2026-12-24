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
