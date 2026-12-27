<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Models\Address\Address;
use App\Models\Bonus\BonusTransaction;
use App\Models\Chat\Chat;
use App\Models\Order\Order;
use App\Support\UserName;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;
    use HasRoles {
        checkPermissionTo as private checkPermissionToUncached;
    }
    use \App\Models\Traits\TransactionalActivityAudit;

    private ?array $permissionDefinitions = null;
    private array $permissionGrants = [];
    private array $permissionGrantRelations = [];
    private ?array $superAdminGrant = null;

    /** Reuse permission definitions within a single read-only authorization batch.
     * Gate callbacks and policies still run for each record. Native permission grants
     * can be reused while the loaded authorization relationships remain unchanged.
     */
    public function withPermissionDefinitions(callable $authorize): mixed
    {
        if ($this->permissionDefinitions !== null) {
            return $authorize();
        }

        $this->permissionDefinitions = [];
        try {
            return $authorize();
        } finally {
            $this->permissionDefinitions = null;
            $this->permissionGrants = [];
            $this->permissionGrantRelations = [];
            $this->superAdminGrant = null;
        }
    }

    public function hasSuperAdminRole(): bool
    {
        if ($this->permissionDefinitions === null || config('permission.teams')) {
            return $this->hasRole('super_admin');
        }

        $roles = $this->getRelations()['roles'] ?? null;
        $state = [$roles, $roles?->count()];
        if ($this->superAdminGrant === null || $this->superAdminGrant[0] !== $state) {
            $allowed = $this->hasRole('super_admin');
            $roles = $this->getRelation('roles');
            $this->superAdminGrant = [[$roles, $roles->count()], $allowed];
        }

        return $this->superAdminGrant[1];
    }

    public function checkPermissionTo($permission, $guardName = null): bool
    {
        if ($this->permissionDefinitions === null || ! in_array($permission, ['view', 'update', 'view orders', 'update orders'], true)
            || $this->getWildcardClass() || config('permission.teams')) {
            return $this->checkPermissionToUncached($permission, $guardName);
        }

        $guard = $guardName ?? $this->getDefaultGuardName();
        $this->permissionDefinitions[$guard] ??= [];
        if (! array_key_exists($permission, $this->permissionDefinitions[$guard])) {
            try {
                $this->permissionDefinitions[$guard][$permission] = $this->filterPermission($permission, $guard);
            } catch (PermissionDoesNotExist) {
                $this->permissionDefinitions[$guard][$permission] = null;
            }
        }

        $definition = $this->permissionDefinitions[$guard][$permission];

        if ($definition === null) {
            return false;
        }

        $relations = $this->permissionRelations();
        if ($relations !== $this->permissionGrantRelations) {
            $this->permissionGrants = [];
            $this->permissionGrantRelations = $relations;
        }
        if (isset($this->permissionGrants[$guard][$permission])) {
            return $this->permissionGrants[$guard][$permission];
        }

        $allowed = $this->checkPermissionToUncached($definition, $guard);
        $this->permissionGrantRelations = $this->permissionRelations();

        return $this->permissionGrants[$guard][$permission] = $allowed;
    }

    /** Spatie invalidates its loaded relations on assignment and revocation. */
    private function permissionRelations(): array
    {
        $relations = $this->getRelations();
        $roles = $relations['roles'] ?? null;
        $direct = $relations['permissions'] ?? null;
        $state = [$direct, $direct?->count(), $roles, $roles?->count()];
        foreach ($roles ?? [] as $role) {
            $permissions = $role->getRelations()['permissions'] ?? null;
            $state[] = [$role, $permissions, $permissions?->count()];
        }

        return $state;
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'first_name',
        'last_name',
        'patronymic',
        'email',
        'password',
        'phone',
        'avatar',
        'email_order_notifications',
        'email_promotions',
        'sms_order_notifications',
        'push_notifications',
        'new_product_notifications',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'registration_consents' => 'array',
            'password' => 'hashed',
            'email_order_notifications' => 'boolean',
            'email_promotions' => 'boolean',
            'sms_order_notifications' => 'boolean',
            'push_notifications' => 'boolean',
            'new_product_notifications' => 'boolean',
        ];
    }

    /**
     * A single synchronization point for legacy writes, admin edits and profile API.
     * A legacy name change invalidates structured parts; structured edits rebuild name.
     */
    protected static function booted(): void
    {
        static::saved(function (self $user): void {
            if ($user->wasChanged(['password', 'auth_email_version', 'email_verified_at'])
                && \Illuminate\Support\Facades\Schema::hasTable('personal_access_tokens')) {
                \App\Services\NativePilot\CustomerSession::revoke($user);
            }
            if ($user->wasChanged('email')) {
                \App\Models\Newsletter\NewsletterSubscriber::where('email', $user->getRawOriginal('email'))
                    ->update(['is_active' => false, 'confirmation_id' => null, 'confirmation_expires_at' => null]);
            }
            if ($user->wasRecentlyCreated || $user->wasChanged(['email', 'email_promotions'])) {
                app(\App\Services\Newsletter\GuestConsent::class)->syncAccount($user, $user->wasRecentlyCreated);
            }
        });
        static::deleting(function (self $user): void {
            if (\Illuminate\Support\Facades\Schema::hasTable('personal_access_tokens')) {
                \App\Services\NativePilot\CustomerSession::revoke($user);
            }
        });
        static::saving(function (self $user): void {
            if ($user->exists && $user->isDirty('email')
                && strtolower(trim((string) $user->getRawOriginal('email'))) !== strtolower(trim($user->email))) {
                $user->auth_email_version = (int) $user->getRawOriginal('auth_email_version') + 1;
                $user->email_verified_at = null;
            }
            foreach (['first_name', 'last_name', 'patronymic'] as $field) {
                if ($user->isDirty($field)) {
                    $user->{$field} = UserName::normalize($user->{$field});
                }
            }

            if (($user->isDirty(['first_name', 'last_name', 'patronymic']) || ! $user->isDirty('name'))
                && $user->first_name !== null && $user->last_name !== null) {
                $user->name = UserName::format($user->first_name, $user->last_name, $user->patronymic);

                return;
            }

            if ($user->isDirty('name') && $user->exists) {
                // Old clients (and admin full-name edits) cannot be trusted to supply name parts.
                $user->first_name = null;
                $user->last_name = null;
                $user->patronymic = null;
            }
        });
    }

    /**
     * Determine whether the user can access the Filament panel (admin_sv).
     * Required for Filament 4 in production — without this, login to admin is denied.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        if ($panel->getId() !== 'admin_sv') {
            return false;
        }

        return $this->isStaff();
    }

    public const STAFF_ROLES = ['super_admin', 'admin', 'manager', 'editor', 'viewer'];

    public function isStaff(): bool
    {
        return $this->hasAnyRole(self::STAFF_ROLES);
    }

    /** Кандидаты, соответствующие штатному допуску admin_sv; сам canAccessPanel проверяется отдельно. */
    public function scopeStaffCandidates(Builder $query): Builder
    {
        return $query->whereHas('roles', static fn ($roles) => $roles->whereIn('roles.name', self::STAFF_ROLES));
    }

    /**
     * Get the addresses for the user.
     */
    public function addresses(): HasMany
    {
        return $this->hasMany(Address::class);
    }

    /**
     * Get the orders for the user.
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * Get the bonus transactions for the user.
     */
    public function bonusTransactions(): HasMany
    {
        return $this->hasMany(BonusTransaction::class);
    }

    /**
     * Get the chats for the user.
     */
    public function chats(): HasMany
    {
        return $this->hasMany(Chat::class);
    }

    /**
     * Get the default address for the user.
     */
    public function defaultAddress(): ?Address
    {
        return $this->addresses()->where('is_default', true)->first();
    }
}
