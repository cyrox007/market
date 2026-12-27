<?php

namespace App\Services\Account;

use App\Models\User;
use Illuminate\Support\Facades\Hash;

/** Existing account credential check; session/token policy belongs to each caller. */
final class PasswordCredential
{
    public static function match(string $email, string $password, bool $lock = false): ?User
    {
        $query = User::query()->where('email', $email);
        if ($lock) { $query->lockForUpdate(); }
        $user = $query->first();
        return $user && Hash::check($password, $user->password) ? $user : null;
    }
}
