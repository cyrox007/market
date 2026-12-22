<?php

namespace App\Console\Commands;

use App\Models\StaffNotificationDelivery;
use App\Models\User;
use App\Services\Audit\ActivityAudit;
use App\Services\StaffNotifications\StaffNotificationOperationsAccess;
use App\Services\StaffNotifications\StaffNotificationReason;
use App\Services\StaffNotifications\StaffNotifications;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

final class ReopenStaffNotificationDelivery extends Command
{
    protected $signature = 'staff-notifications:reopen-delivery {id : ID доставки} {--actor= : ID уполномоченного сотрудника} {--confirmed-not-sent : Подтверждено внешней сверкой, что доставка не принята} {--worker-stopped : Прежний обработчик достоверно остановлен}';

    protected $description = 'Возобновить одну завершившуюся ошибкой служебную доставку';

    public function handle(StaffNotifications $notifications, StaffNotificationOperationsAccess $access, ActivityAudit $audit): int
    {
        $id = filter_var($this->argument('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $actorId = filter_var($this->option('actor'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $actor = $actorId === false ? null : User::query()->find($actorId);
        if ($id === false || ! $actor || ! $access->canRecover($actor) || ! $audit->enabled()) {
            if ($actor && $id !== false && $audit->enabled()) {
                $audit->bestEffort('admin', 'staff_notifications.reopen_delivery', 'staff_notification_delivery', $id,
                    'denied', context: $audit->context($actor));
            }
            $this->error('Ручной повтор требует разрешённого сотрудника, точного ID и включённого журнала аудита.');

            return self::FAILURE;
        }

        try {
            $reopened = DB::transaction(function () use ($id, $actor, $notifications, $access, $audit): bool {
                $row = StaffNotificationDelivery::query()->lockForUpdate()->find($id);
                $uncertain = $row?->uncertain_at !== null;
                $confirmed = $uncertain && (bool) $this->option('confirmed-not-sent');
                $stopped = $uncertain && (bool) $this->option('worker-stopped');
                $actor = $actor->fresh();
                $allowed = $actor && $access->canRecover($actor)
                    && (! $uncertain || ($confirmed && $stopped && $access->canViewQuarantine($actor)));
                $reopened = $allowed && $notifications->reopenDelivery($id, $confirmed && $stopped);
                // Успех ручного изменения и аудит фиксируются атомарно.
                $audit->record('admin', 'staff_notifications.reopen_delivery', 'staff_notification_delivery', $id,
                    $reopened ? 'success' : 'denied', [
                        'confirmed_not_sent' => $confirmed, 'worker_stopped' => $stopped,
                        'previous_reason_code' => StaffNotificationReason::tryFrom((string) $row?->reason_code)?->value,
                    ], $audit->context($actor));

                return $reopened;
            }, 3);
        } catch (Throwable $failure) {
            logger()->warning('Сбой ручного повтора служебной доставки', ['id' => $id, 'failure_type' => $failure::class]);
            $this->error('Ручной повтор не зафиксирован; проверьте состояние журнала и доставки.');

            return self::FAILURE;
        }

        if (! $reopened) {
            $this->error('Доставка недоступна для повтора. Для неизвестного исхода нужны отдельное разрешение, внешняя сверка и остановка прежнего обработчика.');

            return self::FAILURE;
        }
        $this->info('Доставка будет поставлена в очередь при следующем восстановлении.');

        return self::SUCCESS;
    }
}
