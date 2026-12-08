<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use SensitiveParameter;

/** Synchronous notification inside the dedicated encrypted registration job. */
final class RegistrationCode extends Notification
{
    public function __construct(#[SensitiveParameter] private readonly string $code) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Код регистрации')
            ->greeting('Здравствуйте!')
            ->line('Код подтверждения почты: '.$this->code)
            ->line('Введите код в форме регистрации. Никому его не сообщайте.')
            ->line('Если вы не начинали регистрацию, проигнорируйте это письмо.');
    }
}
