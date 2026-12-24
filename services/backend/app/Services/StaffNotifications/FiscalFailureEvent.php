<?php

namespace App\Services\StaffNotifications;

final class FiscalFailureEvent extends OrderLifecycleNotification
{
    public const CODE = 'fiscalization.review';

    public function code(): string
    {
        return self::CODE;
    }

    public function definition(): array
    {
        return [
            'title' => 'Ошибка фискализации',
            'description' => 'Фискальная операция требует проверки.',
            'category' => 'Заказы',
            'channels' => [],
            'subscribed' => true,
            'action' => 'Открыть заказ',
        ];
    }

    public function message(array $payload): array
    {
        return [
            'title' => 'Требуется проверка кассового чека',
            'body' => 'Проверьте состояние операции в карточке заказа.',
        ];
    }

    public function mailMessage(array $payload): ?array
    {
        return null;
    }
}
