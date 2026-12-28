<?php

namespace App\Services\CustomerNotifications;

use App\Mail\SupportReplyMail;
use App\Models\CustomerNotificationEvent;
use App\Models\Mail\MailEvent;
use App\Models\SupportConversation;
use App\Services\Mail\MailDeliveryPolicy;

/** Не передаём текст обращения, идентификаторы или гостевой ключ в письмо. */
final class SupportReplyMailSender
{
    public const CODE = 'support.reply';

    public function recipient(CustomerNotificationEvent $event): ?string
    {
        if (! config('customer_notifications.mail.support_reply') || $event->type !== self::CODE
            || $event->order_id !== null || ! $event->support_conversation_id
            || ! preg_match('/^support\.reply:([1-9][0-9]*)$/D', $event->event_key, $match)) {
            return null;
        }
        $conversation = SupportConversation::query()->find($event->support_conversation_id);
        if (! $conversation || $conversation->owner_id !== $event->owner_id || $conversation->purged_at
            || $conversation->isRestricted() || $conversation->state === 'spam'
            || $conversation->customer_read_id >= (int) $match[1]
            || ! $conversation->messages()->whereKey($match[1])->where('author', 'manager')->exists()) {
            return null;
        }
        if ($conversation->owner_id !== null) {
            $owner = $conversation->owner()->first(['id', 'email', 'email_verified_at']);
            $email = $owner?->email_verified_at ? $owner->email : null;
        } else {
            $email = $conversation->guest_digest !== null ? ($conversation->guest_contact['email'] ?? null) : null;
        }

        return is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    public function prepare(CustomerNotificationEvent $event, #[\SensitiveParameter] string $recipient): ?PreparedMail
    {
        if ($this->recipient($event) !== $recipient || ! $this->allowed($recipient)) { return null; }
        $mailer = (string) config('mail.default');
        $transport = config('mail.mailers.'.$mailer.'.transport');
        if (! in_array($transport, ['smtp', 'sendmail'], true) && ! (app()->environment('testing') && $transport === 'array')) {
            throw new \RuntimeException('Для покупательских доставок требуется прямой почтовый транспорт.');
        }
        $template = MailEvent::findByCode(self::CODE)?->getActiveTemplate();
        if (! $template || ! $template->is_active) { return null; }
        $rendered = $template->replaceVariables([], html: true);
        $mailable = (new SupportReplyMail($event->owner_id === null, $rendered['body']))->subject($rendered['subject']);

        return new PreparedMail($event->id, self::CODE, $recipient, $mailer, $mailable);
    }

    public function send(object $prepared): void
    {
        if (! $prepared instanceof PreparedMail || $prepared->code !== self::CODE) {
            throw new \LogicException('Неверный тип подготовленного письма поддержки.');
        }
        $event = CustomerNotificationEvent::query()->find($prepared->eventId);
        if (! $event || $this->recipient($event) !== $prepared->recipient || ! $this->allowed($prepared->recipient)
            || ! MailEvent::findByCode(self::CODE)?->getActiveTemplate()) {
            throw new SuppressedMail('Получатель или применимость изменились.');
        }
        app(SendPreparedCustomerMail::class)->send($prepared);
    }

    private function allowed(#[\SensitiveParameter] string $recipient): bool
    {
        return MailEvent::findByCode(self::CODE)?->category === 'transactional'
            && app(MailDeliveryPolicy::class)->deliver(self::CODE, $recipient, fn () => true);
    }
}
