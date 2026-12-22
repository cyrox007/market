<?php

namespace Tests\Unit\Services;

use App\Services\Mail\MailDeliveryException;
use App\Services\Mail\StaffSmtpTransport;
use App\Services\StaffNotifications\RetryableDeliveryFailure;
use App\Services\StaffNotifications\PermanentDeliveryFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use App\Services\StaffNotifications\SuppressedDelivery;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Email;

final class StaffSmtpTransportTest extends TestCase
{
    private const ACTIVATION_ID = '123e4567-e89b-42d3-a456-426614174000';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'staff_notifications.mail_enabled' => true,
            'staff_notifications.mail_activation_id' => self::ACTIVATION_ID,
        ]);
    }

    public static function replies(): array
    {
        return [
            'SMTP принял' => ['accept', null, true, false, 1],
            'SMTP не запущен' => ['closed-port', RetryableDeliveryFailure::class, false, true, 0],
            'Отказ до MAIL FROM' => ['reject-connection', RetryableDeliveryFailure::class, false, true, 0],
            'Временный отказ после DATA' => ['reject-451', RetryableDeliveryFailure::class, false, true, 1],
            'Окончательный отказ после DATA' => ['reject-550', RetryableDeliveryFailure::class, false, true, 1],
            'Соединение оборвано после DATA' => ['drop-ack', MailDeliveryException::class, false, false, 1],
        ];
    }

    #[DataProvider('replies')]
    public function test_classifies_actual_smtp_outcome(
        string $mode,
        ?string $expectedType,
        bool $accepted,
        bool $confirmedNotSent,
        int $sentMessages,
    ): void {
        $process = proc_open([PHP_BINARY, __DIR__.'/../../Fixtures/staff-smtp-transport.php', $mode],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $smtp = null;
        try {
            fclose($pipes[0]);
            stream_set_timeout($pipes[1], 6);
            $port = trim((string) fgets($pipes[1]));
            self::assertTrue(ctype_digit($port) && (int) $port > 0, 'Локальный SMTP должен запуститься.');
            $smtp = new SmtpTransport((new SocketStream)->setHost('127.0.0.1')
                ->setPort((int) $port)->disableTls()->setTimeout(2));
            $channel = new StaffSmtpTransport($smtp, 'employee@example.test', self::ACTIVATION_ID);
            $message = (new Email)->from('store@example.test')->to('employee@example.test')
                ->subject('Синтетическое письмо')->text('Синтетическое содержимое');
            $failure = null;
            $sent = null;
            try {
                $sent = $channel->send($message);
            } catch (\Throwable $error) {
                $failure = $error;
            }
            self::assertSame($expectedType, $failure === null ? null : $failure::class);
            self::assertSame($accepted, $sent !== null);
            self::assertSame($accepted, $channel->accepted());
            self::assertSame($confirmedNotSent, $channel->confirmedNotSent());
            if ($failure) {
                self::assertNull($failure->getPrevious(), 'Исходная SMTP-ошибка не покидает транспорт.');
                self::assertStringNotContainsString('synthetic', $failure->getMessage());
                self::assertStringNotContainsString('example.test', $failure->getMessage());
            }
            $smtp->stop();
            self::assertSame((string) $sentMessages, trim((string) fgets($pipes[1])));
        } finally {
            $smtp?->stop();
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (proc_get_status($process)['running']) {
                proc_terminate($process);
            }
            proc_close($process);
        }
    }

    public function test_rejects_invalid_envelope_before_any_transport_attempt(): void
    {
        $channel = new StaffSmtpTransport(new SmtpTransport(), 'employee@example.test', self::ACTIVATION_ID);
        $message = (new Email)->from('store@example.test')->to('other@example.test')
            ->subject('Синтетическое письмо')->text('Синтетическое содержимое');

        try {
            $channel->send($message);
            self::fail('Неожиданный получатель должен быть отклонён до подключения SMTP.');
        } catch (PermanentDeliveryFailure $failure) {
            self::assertNull($failure->getPrevious());
            self::assertStringNotContainsString('example.test', $failure->getMessage());
            self::assertTrue($channel->confirmedNotSent());
            self::assertFalse($channel->accepted());
        }
    }

    public function test_rejects_stale_activation_before_any_transport_attempt(): void
    {
        $channel = new StaffSmtpTransport(new SmtpTransport(), 'employee@example.test', self::ACTIVATION_ID);
        config(['staff_notifications.mail_activation_id' => '123e4567-e89b-42d3-a456-426614174001']);
        $message = (new Email)->from('store@example.test')->to('employee@example.test')
            ->subject('Синтетическое письмо')->text('Синтетическое содержимое');

        $this->expectException(SuppressedDelivery::class);
        try {
            $channel->send($message);
        } finally {
            self::assertTrue($channel->confirmedNotSent());
            self::assertFalse($channel->accepted());
        }
    }
}
