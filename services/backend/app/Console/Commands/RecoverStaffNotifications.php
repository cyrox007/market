<?php

namespace App\Console\Commands;

use App\Services\StaffNotifications\StaffNotifications;
use Illuminate\Console\Command;

final class RecoverStaffNotifications extends Command
{
    protected $signature = 'staff-notifications:recover {--limit=100}';

    protected $description = 'Возобновить обработку служебных уведомлений';

    public function handle(StaffNotifications $notifications): int
    {
        $result = $notifications->recover((int) $this->option('limit'));
        $this->info(sprintf('Проверено событий: %d; доставок: %d.', $result['events'], $result['deliveries']));

        return self::SUCCESS;
    }
}
