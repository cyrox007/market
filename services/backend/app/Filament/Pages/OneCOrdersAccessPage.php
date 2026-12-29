<?php

namespace App\Filament\Pages;

use App\Services\Integration\OneCOrdersAccessTokens;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use UnitEnum;

class OneCOrdersAccessPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static ?string $navigationLabel = 'Доступ 1С к заказам';

    protected static ?string $title = 'Доступ 1С к заказам';

    protected static string|UnitEnum|null $navigationGroup = 'Интеграции';

    protected static ?int $navigationSort = 30;

    protected static ?string $slug = 'onec-orders-access';

    protected string $view = 'filament.pages.onec-orders-access';

    public string $name = '';

    /** Expiration as a UTC calendar day, inclusive; blank = no expiration. */
    public string $expiresOn = '';

    /** Optional comma-separated exact IPv4/IPv6 addresses. */
    public string $allowedIps = '';

    public array $abilities = [OneCOrdersAccessTokens::READ_ABILITY];

    #[Locked]
    public ?int $editingTokenId = null;

    public array $editingAbilities = [];

    public const ABILITY_LABELS = [
        OneCOrdersAccessTokens::READ_ABILITY => 'Чтение заказов',
        OneCOrdersAccessTokens::READ_PRODUCTS_ABILITY => 'Чтение товаров',
        OneCOrdersAccessTokens::WRITE_STATUS_ABILITY => 'Подтверждение выгрузки заказов',
        OneCOrdersAccessTokens::TEST_READ_ABILITY => 'ТЕСТ: чтение двух синтетических заказов',
        OneCOrdersAccessTokens::TEST_WRITE_ABILITY => 'ТЕСТ: подтверждение двух синтетических заказов',
    ];

    /** Visible only until this page is refreshed or explicitly dismissed. */
    #[Locked]
    public ?string $issuedToken = null;

    #[Locked]
    public ?int $issuedTokenId = null;

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasRole('super_admin');
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->issuedToken = null;
        $this->issuedTokenId = null;
    }

    public function issueToken(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->validate([
            'name' => ['required', 'string', 'max:120'],
            'abilities' => ['required', 'array', 'list', 'min:1', 'max:3'],
            'abilities.*' => ['string', 'distinct', Rule::in(array_keys(self::ABILITY_LABELS))],
            'expiresOn' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'allowedIps' => ['nullable', 'string', 'max:1000'],
        ]);

        $ips = trim($this->allowedIps) === ''
            ? [] : preg_split('/[\s,;]+/', trim($this->allowedIps), -1, PREG_SPLIT_NO_EMPTY);

        $created = app(OneCOrdersAccessTokens::class)->issue(
            $this->name,
            $this->expiresOn !== '' ? $this->expiresOn : null,
            $ips,
            (int) auth()->id(),
            request()->ip(),
            $this->abilities
        );
        $this->issuedToken = $created['token'];
        $this->issuedTokenId = $created['id'];
        $this->reset('name', 'expiresOn', 'allowedIps', 'abilities');

        Notification::make()->title('Токен выпущен')
            ->body('Скопируйте новый секрет сейчас: после закрытия страницы его нельзя получить повторно.')
            ->success()->send();
    }

    public function dismissIssuedToken(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->issuedToken = null;
        $this->issuedTokenId = null;
    }

    public function editTokenAbilities(int $id): void
    {
        abort_unless(static::canAccess(), 403);
        $token = DB::table('onec_orders_access_tokens')
            ->whereNull('revoked_at')->find($id, ['expires_at', 'abilities']);
        if ($token === null || ($token->expires_at !== null && Carbon::parse($token->expires_at, 'UTC')->isPast())) {
            Notification::make()->title('Токен больше не активен')->warning()->send();

            return;
        }

        $this->resetValidation();
        $this->editingTokenId = $id;
        $this->editingAbilities = json_decode($token->abilities, true) ?? [];
    }

    public function saveTokenAbilities(): void
    {
        abort_unless(static::canAccess(), 403);
        if ($this->editingTokenId === null) {
            return;
        }

        $this->validate([
            'editingAbilities' => ['required', 'array', 'list', 'min:1', 'max:3'],
            'editingAbilities.*' => ['string', 'distinct', Rule::in(array_keys(self::ABILITY_LABELS))],
        ]);

        $updated = app(OneCOrdersAccessTokens::class)->updateAbilities(
            $this->editingTokenId, $this->editingAbilities, (int) auth()->id(), request()->ip(),
        );
        $this->cancelTokenAbilities();

        Notification::make()
            ->title($updated ? 'Права токена сохранены' : 'Токен больше не активен')
            ->color($updated ? 'success' : 'warning')->send();
    }

    public function cancelTokenAbilities(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->reset('editingTokenId', 'editingAbilities');
        $this->resetValidation();
    }

    public function revokeToken(int $id): void
    {
        abort_unless(static::canAccess(), 403);
        $revoked = app(OneCOrdersAccessTokens::class)->revoke($id, (int) auth()->id(), request()->ip());
        if ($this->editingTokenId === $id) {
            $this->cancelTokenAbilities();
        }
        if ($this->issuedTokenId === $id) {
            $this->issuedToken = null;
            $this->issuedTokenId = null;
        }

        Notification::make()
            ->title($revoked ? 'Доступ 1С отозван' : 'Токен уже отозван или не найден')
            ->color($revoked ? 'success' : 'warning')->send();
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);

        return [
            'tokens' => DB::table('onec_orders_access_tokens')
                ->select(['id', 'name', 'token_hint', 'abilities', 'allowed_ips',
                    'expires_at', 'revoked_at', 'created_at', 'last_used_at', 'last_used_ip', 'created_by'])
                ->orderByDesc('id')->limit(100)->get(),
            'events' => DB::table('onec_orders_access_token_events')
                ->select(['token_id', 'actor_id', 'event', 'ip', 'created_at'])
                ->orderByDesc('id')->limit(30)->get(),
        ];
    }
}
