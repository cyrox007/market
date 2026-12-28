<?php

namespace Tests\Feature\Services;

use App\Filament\Resources\SupportConversations\Pages\ViewConversation;
use App\Jobs\DeliverCustomerNotification;
use App\Models\CustomerNotificationDelivery;
use App\Models\CustomerNotificationEvent;
use App\Models\Mail\MailEvent;
use App\Models\Mail\MailEventLog;
use App\Models\SupportConversation;
use App\Models\User;
use App\Services\CustomerNotifications\ConfirmedNotSent;
use App\Services\CustomerNotifications\Deliveries;
use App\Services\CustomerNotifications\OrderMailSender;
use App\Services\CustomerNotifications\SendPreparedCustomerMail;
use App\Services\SupportChat\Conversations;
use Filament\Facades\Filament;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SupportReplyMailTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        config(['mail.default' => 'array', 'app.frontend_url' => 'https://store.example.test',
            'customer_notifications.mail.support_reply' => true]);
    }

    private function manager(): User
    {
        $manager = User::factory()->create();
        $manager->assignRole(Role::findOrCreate('manager', 'web'));
        $manager->givePermissionTo(['viewAny support_conversations', 'view support_conversations', 'update support_conversations', 'moderate support_conversations']);
        return $manager;
    }

    private function conversation(?User $buyer = null, ?string $email = 'guest@example.test'): SupportConversation
    {
        return app(Conversations::class)->start($buyer?->id, 'synthetic-guest-'.Str::uuid(), 'Где товар? Частный текст клиента.',
            (string) Str::uuid(), $email === null ? null : ['first_name' => 'Секретное имя', 'email' => $email]);
    }

    private function reply(SupportConversation $row, ?User $manager = null): CustomerNotificationDelivery
    {
        $message = app(Conversations::class)->managerMessage($row->id, $manager ?? $this->manager(), 'Частный ответ менеджера.', (string) Str::uuid());
        return CustomerNotificationEvent::where('event_key', 'support.reply:'.$message->id)->sole()->deliveries()->sole();
    }

    private function process(CustomerNotificationDelivery $delivery): void
    {
        app(Deliveries::class)->process($delivery->id, app(OrderMailSender::class));
    }

    public function test_auth_and_guest_actual_manager_form_queues_neutral_mail_once_after_commit(): void
    {
        $buyer = User::factory()->create(['email' => 'buyer@example.test', 'email_order_notifications' => false, 'email_promotions' => false]);
        $rows = [$this->conversation($buyer), $this->conversation()];
        $manager = $this->manager();
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        $this->actingAs($manager, 'web');
        $sent = [];
        Event::listen(MessageSent::class, function (MessageSent $event) use (&$sent): void {
            $sent[] = $event->message;
        });
        foreach ($rows as $index => $row) {
            DB::beginTransaction();
            Livewire::test(ViewConversation::class, ['record' => $row->id])->set('body', 'Частный ответ менеджера.')
                ->call('reply')->assertHasNoErrors();
            $reply = $row->messages()->where('author', 'manager')->sole();
            $event = CustomerNotificationEvent::where('event_key', 'support.reply:'.$reply->id)->sole();
            $delivery = $event->deliveries()->sole();
            Queue::assertNotPushed(DeliverCustomerNotification::class, fn ($job) => $job->deliveryId === $delivery->id);
            $this->assertSame($reply->id, app(Conversations::class)->managerMessage($row->id, $manager, $reply->body, $reply->nonce)->id);
            $this->assertCount(1, $event->deliveries);
            DB::commit();
            Queue::assertPushed(DeliverCustomerNotification::class, fn ($job) => $job->deliveryId === $delivery->id);
            $this->assertSame($index ? null : $buyer->id, $event->owner_id);
            $this->assertStringNotContainsString('example.test', json_encode($delivery->toArray()));
            $this->assertStringNotContainsString('Частный', $event->body);
            $this->process($delivery);
            $this->process($delivery);
            $this->assertSame('sent', $delivery->fresh()->state);
            $this->assertSame(1, $delivery->fresh()->attempts);
        }
        $this->assertCount(2, $sent);
        foreach ($sent as $i => $mail) {
            $this->assertSame($i ? 'guest@example.test' : 'buyer@example.test', $mail->getTo()[0]->getAddress());
            $this->assertCount(1, $mail->getTo());
            $this->assertContains($mail->getSubject(), ['Менеджер ответил на обращение']);
            foreach ([$mail->getHtmlBody(), $mail->getTextBody()] as $body) {
                $this->assertStringContainsString('https://store.example.test/support', $body);
                $this->assertStringNotContainsString('support?', $body);
                $this->assertStringNotContainsString('Частный', $body);
                $this->assertStringNotContainsString('Секретное имя', $body);
                $this->assertStringNotContainsString($rows[$i]->guest_digest ?? 'unrelated-secret', $body);
                $this->assertStringContainsString($i ? 'том же браузере' : 'свой аккаунт', $body);
            }
        }
        $this->assertSame(0, MailEventLog::count());
        $this->assertSame(1, CustomerNotificationEvent::visibleTo($buyer->id)->where('type', 'support.reply')->count());
    }

    public function test_rollback_disabled_invalid_and_unverified_do_not_enqueue_mail(): void
    {
        $row = $this->conversation();
        DB::beginTransaction();
        $delivery = $this->reply($row);
        DB::rollBack();
        $this->assertNull($delivery->fresh());
        $this->assertSame(0, $row->messages()->where('author', 'manager')->count());
        Queue::assertNotPushed(DeliverCustomerNotification::class);
        $manager = $this->manager();
        foreach ([$this->conversation(User::factory()->unverified()->create()), $this->conversation(null, null), $this->conversation(null, 'invalid')] as $target) {
            app(Conversations::class)->managerMessage($target->id, $manager, 'Ответ.', (string) Str::uuid());
        }
        config(['customer_notifications.mail.support_reply' => false]);
        app(Conversations::class)->managerMessage($this->conversation()->id, $manager, 'Ответ.', (string) Str::uuid());
        app(Conversations::class)->managerMessage($this->conversation(User::factory()->create())->id, $manager, 'Ответ.', (string) Str::uuid());
        $this->assertDatabaseCount('customer_notification_deliveries', 0);
        Queue::assertNotPushed(DeliverCustomerNotification::class);
    }

    public function test_changed_identity_read_quarantine_and_disabled_event_are_suppressed_but_closed_can_send(): void
    {
        $buyer = User::factory()->create();
        $row = $this->conversation($buyer);
        $delivery = $this->reply($row);
        $buyer->update(['email' => 'new@example.test']);
        $this->process($delivery);
        $this->assertSame('skipped', $delivery->fresh()->state);

        $changed = $this->conversation();
        $delivery = $this->reply($changed);
        app(Conversations::class)->claimGuest($buyer->id, $changed->guest_digest);
        $this->process($delivery);
        $this->assertSame('skipped', $delivery->fresh()->state);
        foreach (['read', 'quarantine', 'purge', 'closed', 'inactive', 'disabled'] as $mode) {
            $row = $this->conversation();
            $delivery = $this->reply($row);
            match ($mode) {
                'read' => $row->refresh()->update(['customer_read_id' => $row->last_manager_id]),
                'quarantine' => $row->update(['moderation_state' => SupportConversation::MODERATION_QUARANTINE]),
                'purge' => $row->update(['purged_at' => now()]),
                'closed' => $row->update(['state' => 'closed']),
                'inactive' => MailEvent::where('code', 'support.reply')->update(['is_active' => false]),
                'disabled' => config(['customer_notifications.mail.support_reply' => false]),
            };
            $this->process($delivery);
            $this->assertSame($mode === 'closed' ? 'sent' : 'skipped', $delivery->fresh()->state, $mode);
            MailEvent::where('code', 'support.reply')->update(['is_active' => true]);
            config(['customer_notifications.mail.support_reply' => true]);
        }
    }

    public function test_rechecks_prepared_recipient_and_rejects_transport_envelope_redirection(): void
    {
        $delivery = $this->reply($this->conversation());
        $event = $delivery->event;
        $sender = app(\App\Services\CustomerNotifications\SupportReplyMailSender::class);
        $prepared = $sender->prepare($event, 'guest@example.test');
        $this->assertNotNull($prepared);
        $event->supportConversation->update(['guest_contact' => ['first_name' => 'Guest', 'email' => 'changed@example.test']]);
        try {
            $sender->send($prepared);
            $this->fail('Prepared message must not be sent to a changed recipient.');
        } catch (\App\Services\CustomerNotifications\SuppressedMail) {
            $this->addToAssertionCount(1);
        }

        $delivery = $this->reply($this->conversation());
        Event::listen(\Illuminate\Mail\Events\MessageSending::class, function ($event): void {
            $event->message->to('redirected@example.test');
        });
        Event::listen(MessageSent::class, function (): void {
            $this->fail('A redirected envelope must never reach the array transport.');
        });
        $this->process($delivery);
        $this->assertSame('skipped', $delivery->fresh()->state);
        $this->assertSame('not_applicable', $delivery->fresh()->reason);
    }

    public function test_retry_confirmed_not_sent_and_never_repeat_ambiguous_transport(): void
    {
        $delivery = $this->reply($this->conversation());
        $transport = $this->createMock(SendPreparedCustomerMail::class);
        $transport->expects($this->exactly(2))->method('send')->willReturnCallback(function () use (&$calls): void {
            $calls = ($calls ?? 0) + 1;
            if ($calls === 1) { throw new ConfirmedNotSent; }
        });
        $this->app->instance(SendPreparedCustomerMail::class, $transport);
        $this->process($delivery);
        $this->assertSame('pending', $delivery->fresh()->state);
        $this->process($delivery);
        $this->travel(31)->seconds();
        $this->process($delivery);
        $this->process($delivery);
        $this->assertSame('sent', $delivery->fresh()->state);
        $this->assertSame(2, $delivery->fresh()->attempts);

        $row = $this->reply($this->conversation());
        $uncertain = $this->createMock(SendPreparedCustomerMail::class);
        $uncertain->expects($this->once())->method('send')->willThrowException(new \RuntimeException('synthetic ambiguous result'));
        $this->app->instance(SendPreparedCustomerMail::class, $uncertain);
        $this->process($row);
        $this->travel(5)->minutes();
        $this->process($row);
        $this->assertSame('uncertain', $row->fresh()->state);
    }
}
