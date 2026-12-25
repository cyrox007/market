<?php

namespace App\Services\CustomerNotifications;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/** Контроль фактического конверта после Laravel listeners и безопасной точки SMTP. */
final class CustomerMailTransport implements TransportInterface
{
    private bool $accepted = false;
    public function __construct(private TransportInterface $inner, #[\SensitiveParameter] private string $recipient) {}
    public function accepted(): bool { return $this->accepted; }
    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        $envelope ??= Envelope::create($message);
        $recipients = $envelope->getRecipients();
        if (count($recipients) !== 1 || mb_strtolower($recipients[0]->getAddress()) !== mb_strtolower($this->recipient)) {
            throw new SuppressedMail('Конверт не соответствует получателю доставки.');
        }
        if ($this->inner instanceof SmtpTransport) {
            $this->inner->setRestartThreshold(PHP_INT_MAX);
            $stream = $this->inner->getStream();
            if ($stream instanceof SocketStream) { $stream->setTimeout(max(.1, min($stream->getTimeout(), 10.0))); }
            try { $this->inner->start(); }
            catch (TransportExceptionInterface) { throw new ConfirmedNotSent('SMTP недоступен до передачи.'); }
        }
        $sent = $this->inner->send($message, $envelope);
        $this->accepted = $sent !== null;
        return $sent;
    }
    public function __toString(): string { return 'customer-notification-transport'; }
}
