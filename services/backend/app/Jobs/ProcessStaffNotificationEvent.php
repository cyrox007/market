<?php

namespace App\Jobs;

use App\Services\StaffNotifications\StaffNotifications;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class ProcessStaffNotificationEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $eventId) {}

    public function handle(StaffNotifications $notifications): void
    {
        $notifications->processEvent($this->eventId);
        $notifications->queueEventDeliveries($this->eventId);
    }
}
