<?php

namespace App\Services\StaffNotifications;

use App\Models\User;
use Filament\Facades\Filament;

/** Независимые эксплуатационные полномочия; не предоставляют доступа к заказам. */
final class StaffNotificationOperationsAccess
{
    public const DIAGNOSE = 'viewAny staff_notifications';
    public const RECOVER = 'recover staff_notifications';
    public const QUARANTINE = 'viewQuarantine staff_notifications';
    public const PERMISSIONS = [self::DIAGNOSE, self::RECOVER, self::QUARANTINE];

    public function canDiagnose(User $user): bool
    {
        return $this->allows($user, self::DIAGNOSE);
    }

    public function canRecover(User $user): bool
    {
        return $this->allows($user, self::RECOVER);
    }

    public function canViewQuarantine(User $user): bool
    {
        return $this->allows($user, self::QUARANTINE);
    }

    /** Вызывающая сторона повторно загружает владельца перед операцией.
     * При построении меню достаточно уже загруженного пользователя панели.
     */
    private function allows(User $user, string $permission): bool
    {
        $panel = Filament::getPanel('admin_sv', true);

        return $panel !== null && $user->canAccessPanel($panel)
            && $user->checkPermissionTo($permission, 'web');
    }
}
