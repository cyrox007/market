<?php

namespace App\Session;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;

/** Срок жизни сессии: сотрудникам админки — не меньше session.operator_lifetime. */
final class OperatorSessionLifetime
{
    public const ROLES = ['super_admin', 'admin', 'manager', 'editor', 'viewer'];

    public static function minutesFor(?Authenticatable $user): int
    {
        $minutes = (int) config('session.lifetime');

        if ($user instanceof User && $user->hasAnyRole(self::ROLES)) {
            return max($minutes, (int) config('session.operator_lifetime', 720));
        }

        return $minutes;
    }
}
