<?php

namespace App\Services\StaffNotifications;

use App\Models\StaffNotificationEvent;
use App\Models\User;
use App\Services\Mail\MailEventService;
use App\Support\UserName;

final class MailDeliveryChannel implements ContextualDeliveryChannel, DescribesStaffNotificationChannel
{
    public function __construct(
        private MailEventService $mail,
        private StaffNotificationLinks $links,
    ) {}

    public function name(): string
    {
        return 'mail';
    }

    public function preferenceLabel(): string
    {
        return 'Электронная почта';
    }

    public function systemAvailable(): bool
    {
        return StaffMailActivation::current() !== null;
    }

    public function accepts(User $recipient): bool
    {
        return is_string($recipient->email) && filter_var(trim($recipient->email), FILTER_VALIDATE_EMAIL) !== false;
    }

    public function prepare(StaffNotificationEvent $event, User $recipient, EventType $type): ?array
    {
        if (! StaffMailActivation::allows($event) || ! $this->accepts($recipient) || ! $type instanceof MailStaffNotificationEvent) {
            return null;
        }
        $message = $type->mailMessage($event->payload);
        $url = $this->links->absoluteFor($event, $recipient);
        if (! $message || $url === null) {
            return null;
        }

        return array_replace($message, ['url' => $url, 'mail_activation_id' => $event->mail_activation_id]);
    }

    public function send(User $recipient, array $message, string $deliveryKey): void
    {
        $activationId = $message['mail_activation_id'] ?? null;
        if (! StaffMailActivation::allowsId(is_string($activationId) ? $activationId : null)) {
            throw new SuppressedDelivery('Служебное письмо не относится к текущей активации канала.');
        }

        $name = UserName::normalize($recipient->name);
        $variables = array_replace($message['variables'], [
            'staff_name' => $name ?? '',
            'staff_greeting' => $name === null ? 'Здравствуйте!' : 'Здравствуйте, '.$name.'!',
        ]);

        $this->mail->sendStaffNotification(
            $message['template'], trim($recipient->email), $variables, $message['url'], $deliveryKey,
        );
    }
}
