<?php

namespace App\Services\StaffNotifications;

use Filament\Resources\Resource;

final readonly class StaffNotificationTarget
{
    /** @param class-string<Resource> $resource */
    public function __construct(
        public string $resource,
        public int|string $recordKey,
        public string $page = 'view',
        public array $parameters = [],
    ) {}
}
