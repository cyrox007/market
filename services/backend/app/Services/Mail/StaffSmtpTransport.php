<?php

namespace App\Services\Mail;

use App\Services\StaffNotifications\RetryableDeliveryFailure;
use App\Services\StaffNotifications\PermanentDeliveryFailure;
use App\Services\StaffNotifications\StaffMailActivation;
use App\Services\StaffNotifications\SuppressedDelivery;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\SendmailTransport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/** Классификация результата внутри почтового транспорта. */
final class StaffSmtpTransport implements TransportInterface
{
    public const MAX_OPERATION_TIMEOUT = 10.0;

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
        private SmtpTransport|SendmailTransport $smtp,
        #[\SensitiveParameter] private string $recipientEmail,
        private string $activationId,
    ) {}

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        $this->assertActive();

        try {
            $envelope ??= Envelope::create($message);
        } catch (\Throwable) {
            throw new PermanentDeliveryFailure('Некорректный конверт служебного письма.');
        }
        $recipients = $envelope->getRecipients();
        if (count($recipients) !== 1 || $recipients[0]->getAddress() !== $this->recipientEmail) {
            // Включая глобальную переадресацию или добавление CC/BCC.
            throw new PermanentDeliveryFailure('Некорректный получатель служебного письма.');
        }

        if ($this->smtp instanceof SendmailTransport) {
            $this->assertActive();
            $this->confirmedNotSent = false;
            try {
                $sent = $this->smtp->send($message, $envelope);
                $this->accepted = $sent !== null;
                $this->confirmedNotSent = $sent === null;

                return $sent;
            } catch (\Throwable) {
                throw new MailDeliveryException('Результат передачи в sendmail неизвестен.');
            }
        }

        try {
            // Отдельное подключение; исключить автоматический restart после
            // успешного DATA/250, который иначе может скрыть факт принятия.
            $this->smtp->setRestartThreshold(PHP_INT_MAX);
            $stream = $this->smtp->getStream();
            if (! $stream instanceof SocketStream) {
                throw new PermanentDeliveryFailure('Требуется сетевой SMTP.');
            }
            $stream->setTimeout(max(0.1, min($stream->getTimeout(), self::MAX_OPERATION_TIMEOUT)));
        } catch (\Throwable) {
            throw new PermanentDeliveryFailure('Некорректная конфигурация SMTP.');
        }

        // Laravel MessageSending и подготовка транспорта могут изменить
        // конфигурацию; повторяем проверку перед фактическим подключением.
        $this->assertActive();

        try {
            $this->smtp->start();
        } catch (TransportExceptionInterface) {
            throw new RetryableDeliveryFailure('SMTP недоступен до передачи письма.');
        } catch (\Throwable) {
            throw new PermanentDeliveryFailure('Невозможно начать SMTP-сеанс.');
        }

        $this->confirmedNotSent = false;
        try {
            $sent = $this->smtp->send($message, $envelope);
            $this->accepted = $sent !== null;
            $this->confirmedNotSent = $sent === null;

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

    private function assertActive(): void
    {
        if (! StaffMailActivation::allowsId($this->activationId)) {
            throw new SuppressedDelivery('Системная активация почтового канала изменилась.');
        }
    }

    public function __toString(): string
    {
        return 'staff-smtp';
    }
}
