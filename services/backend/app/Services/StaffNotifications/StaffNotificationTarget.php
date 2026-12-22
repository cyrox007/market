<?php

namespace App\Services\StaffNotifications;

use App\Models\User;
use Closure;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Builder;

final readonly class StaffNotificationTarget
{
    /**
     * @param class-string<Resource> $resource
     * @param (Closure(User): Builder)|null $recipientQuery Явная выборка для указанного получателя, не зависящая от HTTP-сессии.
     */
    public function __construct(
        public string $resource,
        public int|string $recordKey,
        public string $page = 'view',
        public array $parameters = [],
        public ?Closure $recipientQuery = null,
    ) {}
}
