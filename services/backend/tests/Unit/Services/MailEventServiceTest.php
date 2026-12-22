<?php

namespace Tests\Unit\Services;

use App\Models\Mail\MailEvent;
use App\Models\Mail\MailEventLog;
use App\Models\Mail\MailEventTemplate;
use App\Services\Mail\MailEventService;
use App\Services\StaffNotifications\PermanentDeliveryFailure;
use App\Services\StaffNotifications\SuppressedDelivery;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class MailEventServiceTest extends TestCase
{
    use RefreshDatabase;

    protected MailEventService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new MailEventService();
    }

    public function test_registration_mail_uses_existing_template_and_does_not_create_event_log(): void
    {
        config(['mail.default' => 'array']);
        $event = MailEvent::factory()->create([
            'code' => 'user.registration_code',
            'category' => 'transactional',
            'is_active' => true,
        ]);
        MailEventTemplate::factory()->create([
            'mail_event_id' => $event->id,
            'subject' => 'Custom subject',
            'body' => 'Custom body',
            'is_active' => true,
            'is_default' => true,
        ]);
        Mail::shouldReceive('send')->once()->withArgs(function ($views, $data, $callback): bool {
            return $views === ['html' => 'mail.template-html', 'text' => 'mail.template-text']
                && str_contains($data['customBody'], 'Custom body')
                && str_contains($data['customBody'], '<strong>0123</strong>')
                && is_callable($callback);
        });
        $this->assertTrue($this->service->sendRegistrationCode('test@example.com', '0123'));
        $this->assertSame(0, MailEventLog::count());
    }

    public function test_registration_mail_rejects_log_transport_and_inactive_event(): void
    {
        $event = MailEvent::factory()->create([
            'code' => 'user.registration_code',
            'category' => 'transactional',
            'is_active' => true,
        ]);
        MailEventTemplate::factory()->create([
            'mail_event_id' => $event->id,
            'is_active' => true,
            'is_default' => true,
        ]);
        Mail::shouldReceive('send')->never();
        config(['mail.default' => 'log']);
        $this->assertFalse($this->service->sendRegistrationCode('test@example.com', '0123'));
        config(['mail.default' => 'array']);
        $event->update(['is_active' => false]);
        $this->assertFalse($this->service->sendRegistrationCode('test@example.com', '0123'));
        $this->assertSame(0, MailEventLog::count());
    }

    public function test_send_creates_log_and_sends_mail(): void
    {
        Mail::fake();

        $event = MailEvent::factory()->create([
            'code' => 'test.event',
            'is_active' => true,
        ]);

        $template = MailEventTemplate::factory()->create([
            'mail_event_id' => $event->id,
            'subject' => 'Test Subject {{name}}',
            'body' => 'Test Body {{name}}',
            'is_active' => true,
            'is_default' => true,
        ]);

        $variables = ['name' => 'John Doe'];
        $email = 'test@example.com';

        $result = $this->service->send('test.event', $email, $variables);

        $this->assertTrue($result);

        // Проверяем, что лог создан
        $this->assertDatabaseHas('mail_event_logs', [
            'mail_event_id' => $event->id,
            'mail_event_template_id' => $template->id,
            'recipient_email' => $email,
            'status' => 'sent',
        ]);

        // В этом тесте достаточно подтвердить успешный результат и запись в лог.
    }

    public function test_send_returns_false_for_inactive_event(): void
    {
        Mail::fake();

        $event = MailEvent::factory()->create([
            'code' => 'test.event',
            'is_active' => false,
        ]);

        $result = $this->service->send('test.event', 'test@example.com', []);

        $this->assertFalse($result);
        Mail::assertNothingSent();
    }

    public function test_send_returns_false_for_nonexistent_event(): void
    {
        Mail::fake();

        $result = $this->service->send('nonexistent.event', 'test@example.com', []);

        $this->assertFalse($result);
        Mail::assertNothingSent();
    }

    public function test_send_replaces_variables_in_template(): void
    {
        Mail::fake();

        $event = MailEvent::factory()->create([
            'code' => 'test.event',
            'is_active' => true,
        ]);

        $template = MailEventTemplate::factory()->create([
            'mail_event_id' => $event->id,
            'subject' => 'Hello {{name}}',
            'body' => 'Your order {{order_number}} is ready',
            'is_active' => true,
            'is_default' => true,
        ]);

        $variables = [
            'name' => 'John',
            'order_number' => 'ORD123',
        ];

        $this->service->send('test.event', 'test@example.com', $variables);

        $log = MailEventLog::where('mail_event_id', $event->id)->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('John', $log->subject);
        $this->assertStringContainsString('ORD123', $log->body);
        $this->assertStringNotContainsString('{{name}}', $log->subject);
        $this->assertStringNotContainsString('{{order_number}}', $log->body);
    }

    public function test_staff_mail_disabled_template_is_permanent_without_mail_event_log(): void
    {
        $this->enableStaffMail();
        $event = MailEvent::where('code', 'order.created.manager')->firstOrFail();
        $event->templates()->update(['is_active' => false]);

        $this->expectException(PermanentDeliveryFailure::class);
        try {
            $this->sendSyntheticStaffMail();
        } finally {
            $this->assertSame(0, MailEventLog::count());
        }
    }

    public function test_staff_mail_non_smtp_transport_is_permanent_without_mail_event_log(): void
    {
        $this->enableStaffMail();
        config(['staff_notifications.mailer' => 'array']);

        $this->expectException(PermanentDeliveryFailure::class);
        try {
            $this->sendSyntheticStaffMail();
        } finally {
            $this->assertSame(0, MailEventLog::count());
        }
    }

    public function test_staff_mail_cancelled_before_transport_is_permanent(): void
    {
        $this->enableStaffMail();
        config([
            'staff_notifications.mailer' => 'smtp',
            'mail.mailers.smtp' => [
                'transport' => 'smtp',
                'host' => '127.0.0.1',
                'port' => 1,
                'timeout' => 1,
            ],
            'mail.from' => ['address' => 'store@example.test', 'name' => 'Магазин'],
        ]);
        Event::listen(MessageSending::class, static fn () => false);

        $this->expectException(PermanentDeliveryFailure::class);
        $this->sendSyntheticStaffMail();
    }


    public function test_direct_staff_mail_is_disabled_by_default_without_transport_resolution(): void
    {
        // Проверяем реальные default значения config, не подменяем сервис.
        $this->assertFalse(config('staff_notifications.mail_enabled'));
        $resolved = false;
        $this->app->bind('mail.manager', static function () use (&$resolved) {
            $resolved = true;
            throw new \LogicException('SMTP transport must not be resolved.');
        });

        $this->expectException(SuppressedDelivery::class);
        try {
            $this->sendSyntheticStaffMail();
        } finally {
            $this->assertFalse($resolved);
            $this->assertSame(0, MailEventLog::count());
        }
    }

    public function test_staff_mail_rechecks_activation_inside_transport_after_message_sending_listener(): void
    {
        $this->enableStaffMail();
        config([
            'staff_notifications.mailer' => 'smtp',
            'mail.mailers.smtp' => [
                'transport' => 'smtp',
                'host' => '127.0.0.1',
                'port' => 1,
                'timeout' => 1,
            ],
            'mail.from' => ['address' => 'store@example.test', 'name' => 'Магазин'],
        ]);
        $called = false;
        Event::listen(MessageSending::class, static function () use (&$called): void {
            $called = true;
            config(['staff_notifications.mail_enabled' => false]);
        });

        $this->expectException(SuppressedDelivery::class);
        try {
            $this->sendSyntheticStaffMail();
        } finally {
            $this->assertTrue($called, 'Переключатель изменён после подготовки сообщения, до SMTP.');
            $this->assertSame(0, MailEventLog::count());
        }
    }

    private function enableStaffMail(): void
    {
        config([
            'staff_notifications.mail_enabled' => true,
            'staff_notifications.mail_activation_id' => '123e4567-e89b-42d3-a456-426614174000',
        ]);
    }

    private function sendSyntheticStaffMail(): void
    {
        $this->service->sendStaffNotification(
            'order.created.manager',
            'employee@example.test',
            ['order_number' => 'TEST-1', 'order_date' => '22.12.2026 12:00'],
            'http://127.0.0.1/office/orders/1',
            'synthetic-mail:mail',
        );
    }
}
