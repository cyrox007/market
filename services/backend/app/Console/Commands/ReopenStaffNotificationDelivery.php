<?php

namespace App\Console\Commands;

use App\Services\StaffNotifications\StaffNotifications;
use Illuminate\Console\Command;

final class ReopenStaffNotificationDelivery extends Command
{
    protected $signature = 'staff-notifications:reopen-delivery {id : ID доставки} {--confirmed-not-sent : Подтверждено сверкой, что доставка не принята}';

    protected $description = 'Возобновить одну завершившуюся ошибкой служебную доставку';

    public function handle(StaffNotifications $notifications): int
    {
        $id = filter_var($this->argument('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || ! $notifications->reopenDelivery($id, (bool) $this->option('confirmed-not-sent'))) {
            $this->error('Доставка недоступна для повтора. Для неизвестного исхода нужна предварительная сверка.');

            return self::FAILURE;
        }
        $this->info('Доставка будет поставлена в очередь при следующем восстановлении.');

        return self::SUCCESS;
    }
}
