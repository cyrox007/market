<?php

namespace App\Services\StaffNotifications;

use App\Models\User;

interface EventType
{
    public function code(): string;

    /** @return array{title: string, description: string, category: string, channels: array<string, bool>, inbox?: bool, subscribed?: bool, action?: string} */
    public function definition(): array;

    /** Проверяет схему и возвращает только разрешённые поля. */
    public function payload(array $input): array;

    /** @return iterable<User> */
    public function recipients(array $payload): iterable;

    /** Повторная проверка действующих полномочий к событию и объекту. */
    public function allows(User $user, array $payload): bool;

    /** @return array{title: string, body: string} */
    public function message(array $payload): array;
}
