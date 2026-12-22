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
            $status->record($result['status'], $result);
            if ($actor) {
                $audit->record('admin', 'staff_notifications.recover_completed',
                    result: $result['status'] === 'completed' ? 'success' : 'error',
                    details: ['limit' => $limit] + $result, context: $audit->context($actor));
            }
            $this->info(sprintf('Выбрано событий: %d; доставок: %d; инициировано постановок: %d; ошибок постановки: %d; пропущено: %d; карантин: %d; отложено: %d.',
                $result['events_selected'], $result['deliveries_selected'], $result['dispatch_initiated'],
                $result['dispatch_errors'], $result['skipped'], $result['quarantined'], $result['deferred']));
            $this->line('Инициированная постановка не подтверждает создание задания или принятие транспортом.');
            if ($result['status'] === 'partial') {
                $this->warn('Частично выполнено. '.($result['reason_code'] === 'queue_driver_unavailable'
                    ? 'Асинхронный драйвер очереди не настроен.' : 'Ошибка постановки в очередь.').' Необработанные доставки сохранены.');

                return self::FAILURE;
            }
            $this->info('Цикл завершён штатно.');

            return self::SUCCESS;
        } catch (Throwable $failure) {
            $status->record('error');
            if ($actor) {
                $audit->bestEffort('admin', 'staff_notifications.recover_completed', result: 'error',
                    details: ['limit' => $limit, 'status' => 'error'], context: $audit->context($actor));
            }
            logger()->warning('Сбой команды служебного восстановления', ['failure_type' => $failure::class]);
            $this->error('Восстановление не завершено штатно. Часть операций могла быть обработана; проверьте состояние записей.');

            return self::FAILURE;
        }
    }
}
