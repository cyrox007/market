<?php

namespace App\Services\Mail;

use App\Services\StaffNotifications\RetryableDeliveryFailure;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/** Классификация только внутри прямого SMTP-вызова (не в callbacks Laravel). */
final class StaffSmtpTransport implements TransportInterface
{
    private bool $accepted = false;

    private bool $confirmedNotSent = true;

    public function accepted(): bool
    {
        return $this->accepted;
    }

    public function confirmedNotSent(): bool
    {
        return $this->confirmedNotSent;
    }

    public function __construct(
        private SmtpTransport $smtp,
        #[\SensitiveParameter] private string $recipientEmail,
    ) {}

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        $envelope ??= Envelope::create($message);
        $recipients = $envelope->getRecipients();
        if (count($recipients) !== 1 || $recipients[0]->getAddress() !== $this->recipientEmail) {
            // Включая глобальную переадресацию или добавление CC/BCC.
            throw new RetryableDeliveryFailure('Некорректный получатель служебного письма.');
        }

        try {
            // Отдельное подключение; исключить автоматический restart после
            // успешного DATA/250, который иначе может скрыть факт принятия.
            $this->smtp->setRestartThreshold(PHP_INT_MAX);
            $stream = $this->smtp->getStream();
            if (! $stream instanceof SocketStream) {
                throw new RetryableDeliveryFailure('Требуется сетевой SMTP.');
            }
            $stream->setTimeout(max(0.1, min($stream->getTimeout(), 10.0)));
            $this->smtp->start();
        } catch (\Throwable) {
            throw new RetryableDeliveryFailure('SMTP недоступен до передачи письма.');
        }

        $this->confirmedNotSent = false;
        try {
            $sent = $this->smtp->send($message, $envelope);
            $this->accepted = $sent !== null;
            return $sent;
        } catch (UnexpectedResponseException $failure) {
            // Явный отрицательный ответ SMTP (включая ответ на завершение DATA).
            // Один получатель и отсутствие failover исключают частичный успех.
            if ($failure->getCode() >= 400 && $failure->getCode() < 600) {
                $this->confirmedNotSent = true;
                throw new RetryableDeliveryFailure('SMTP не принял служебное письмо.');
            }
            throw new MailDeliveryException('Результат SMTP-передачи неизвестен.');
        } catch (\Throwable) {
            throw new MailDeliveryException('Результат SMTP-передачи неизвестен.');
        }
    }

    public function __toString(): string
    {
        return 'staff-smtp';
    }
}
