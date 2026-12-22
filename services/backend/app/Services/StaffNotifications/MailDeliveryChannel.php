<?php

namespace App\Services\StaffNotifications;

use App\Models\StaffNotificationEvent;
use App\Models\User;
use App\Services\Mail\MailEventService;

final class MailDeliveryChannel implements ContextualDeliveryChannel
{
    public function __construct(
        private MailEventService $mail,
        private StaffNotificationLinks $links,
    ) {}

    public function name(): string
    {
        return 'mail';
    }

    public function accepts(User $recipient): bool
    {
        return is_string($recipient->email) && filter_var(trim($recipient->email), FILTER_VALIDATE_EMAIL) !== false;
    }

    public function prepare(StaffNotificationEvent $event, User $recipient, EventType $type): ?array
    {
        if (! $this->accepts($recipient) || ! $type instanceof MailStaffNotificationEvent) {
            return null;
        }
        $message = $type->mailMessage($event->payload);
        $url = $this->links->absoluteFor($event, $recipient);
        if (! $message || $url === null) {
            return null;
        }

        return array_replace($message, ['url' => $url]);
    }

    public function send(User $recipient, array $message, string $deliveryKey): void
    {
        $this->mail->sendStaffNotification(
            $message['template'], trim($recipient->email), $message['variables'], $message['url'], $deliveryKey,
        );
    }
}
