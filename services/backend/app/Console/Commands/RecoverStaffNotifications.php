<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Audit\ActivityAudit;
use App\Services\StaffNotifications\StaffNotificationOperationsAccess;
use App\Services\StaffNotifications\StaffNotificationRecoveryStatus;
use App\Services\StaffNotifications\StaffNotifications;
use Illuminate\Console\Command;
use Throwable;

final class RecoverStaffNotifications extends Command
{
    protected $signature = 'staff-notifications:recover {--limit=100} {--actor= : ID уполномоченного сотрудника для ручного запуска} {--scheduled : Штатный запуск планировщиком}';

    protected $description = 'Возобновить обработку служебных уведомлений';

    public function handle(StaffNotifications $notifications, StaffNotificationOperationsAccess $access,
        StaffNotificationRecoveryStatus $status, ActivityAudit $audit): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($limit === false) {
            $this->error('Некорректный размер пакета.');

            return self::FAILURE;
        }
        $limit = min($limit, 500);
        $actor = null;
        if ($this->option('scheduled')) {
            if ($this->option('actor') !== null || ! config('staff_notifications.recovery_enabled')) {
                $this->error('Штатный планировщик восстановления не разрешён.');

                return self::FAILURE;
            }
        } else {
            $actorId = filter_var($this->option('actor'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $actor = $actorId === false ? null : User::query()->find($actorId);
            if (! $actor || ! $access->canRecover($actor) || ! $audit->enabled()) {
                if ($actor && $audit->enabled()) {
                    $audit->bestEffort('admin', 'staff_notifications.recover_started', result: 'denied',
                        details: ['limit' => $limit], context: $audit->context($actor));
                }
                $this->error('Ручное восстановление требует разрешённого сотрудника и включённого журнала аудита.');

                return self::FAILURE;
            }
            try {
                // Без обязательной записи инициатора не начинаем ручной запуск.
                $audit->record('admin', 'staff_notifications.recover_started',
                    details: ['limit' => $limit], context: $audit->context($actor));
            } catch (Throwable) {
                $this->error('Не удалось зафиксировать ручное восстановление; обработка не начата.');

                return self::FAILURE;
            }
        }

        try {
            $result = $notifications->recover($limit);
            $status->record('completed', $result);
            if ($actor) {
                $audit->record('admin', 'staff_notifications.recover_completed',
                    details: ['limit' => $limit] + $result, context: $audit->context($actor));
            }
            $this->info(sprintf('Выбрано событий: %d; инициировано постановок доставок: %d. Это не число принятых транспортом.', $result['events'], $result['deliveries']));

            return self::SUCCESS;
        } catch (Throwable $failure) {
            $status->record('error');
            if ($actor) {
                $audit->bestEffort('admin', 'staff_notifications.recover_completed', result: 'error',
                    details: ['limit' => $limit], context: $audit->context($actor));
            }
            logger()->warning('Сбой команды служебного восстановления', ['failure_type' => $failure::class]);
            $this->error('Восстановление не завершено штатно. Часть операций могла быть обработана; проверьте состояние записей.');

            return self::FAILURE;
        }
    }
}
