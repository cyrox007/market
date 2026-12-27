<?php

declare(strict_types=1);

namespace App\Services\NativePilot;

use App\Models\Settings\PublicAuthSettings;
use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;

final class CustomerSession
{
    public const PREFIX = 'market-android-pilot:';
    public const ABILITY = 'market:android-pilot';
    public const MINUTES = 15;
    public const MAX_SESSIONS = 5;
    private const ROUTES = ['native-pilot.me', 'native-pilot.logout', 'native-pilot.orders', 'native-pilot.order', 'native-pilot.notifications', 'native-pilot.summary', 'native-pilot.read', 'native-pilot.settings', 'native-pilot.settings.update'];

    public static function permittedRoute(): bool
    {
        return in_array(request()->route()?->getName(), self::ROUTES, true);
    }

    public static function marked(PersonalAccessToken $token): bool
    {
        return str_starts_with((string) $token->name, self::PREFIX) || in_array(self::ABILITY, $token->abilities ?? [], true);
    }

    public static function eligible(User $user): bool
    {
        // Current storefront customers are role-less. Staff/custom privileged identities
        // must never enter this narrowly scoped pilot, even while using valid credentials.
        return $user->email_verified_at !== null && ! $user->roles()->exists() && ! $user->permissions()->exists();
    }

    public static function name(User $user): string
    {
        // Invalidates credentials even if the password/email was changed by another writer.
        return self::PREFIX.hash_hmac('sha256', json_encode([$user->id, $user->getAuthPassword(), $user->auth_email_version, $user->email_verified_at?->toISOString()], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    public static function valid(PersonalAccessToken $token, User $user): bool
    {
        return config('native_pilot.enabled') === true && self::permittedRoute()
            && PublicAuthSettings::current()->login_enabled && self::eligible($user)
            && $token->tokenable_id === $user->getKey() && $token->tokenable_type === $user->getMorphClass()
            && $token->abilities === [self::ABILITY] && $token->expires_at !== null && $token->expires_at->isFuture()
            && hash_equals(self::name($user), (string) $token->name);
    }

    public static function authorizeSanctum(PersonalAccessToken $token, bool $valid): bool
    {
        // Never allow native tokens to authenticate outside the exact route boundary;
        // never admit a legacy/general-purpose bearer into the Android pilot.
        if (self::marked($token) || self::permittedRoute()) {
            return $valid && $token->tokenable instanceof User && self::valid($token, $token->tokenable);
        }
        return $valid;
    }

    public static function revoke(User $user): void
    {
        $user->tokens()->where('name', 'like', self::PREFIX.'%')->delete();
    }
}
