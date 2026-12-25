<?php

namespace App\Filament\Pages;

use App\Models\User;
use App\Services\StaffNotifications\StaffNotificationDiagnostics as Diagnostics;
use App\Services\StaffNotifications\StaffNotificationOperationsAccess;
use App\Services\StaffNotifications\StaffNotificationReason;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Locked;

final class StaffNotificationDiagnostics extends Page
{
    protected static ?string $title = 'Эксплуатация служебных уведомлений';
    protected static ?string $navigationLabel = 'Служебные уведомления';
    protected static string|\UnitEnum|null $navigationGroup = 'Аудит и безопасность';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-bell-alert';
    protected static ?string $slug = 'staff-notification-diagnostics';
    protected string $view = 'filament.pages.staff-notification-diagnostics';

    private const LIMIT = 25;
    private const STATUSES = [
        'pending' => 'Ожидает обработки', 'processed' => 'Обработано',
        'deferred' => 'Ожидает повтора', 'failed' => 'Окончательная ошибка',
        'sent' => 'Принято транспортом', 'skipped' => 'Пропущено',
        'uncertain' => 'Неопределённый результат',
        'active_lease' => 'Активная операция', 'expired_lease' => 'Просроченная операция',
        'exhausted' => 'Исчерпаны попытки',
    ];

    public array $draft = [
        'from' => '', 'to' => '', 'type' => '', 'channel' => '',
        'status' => '', 'reason' => '', 'event_id' => '', 'delivery_id' => '',
    ];

    #[Locked]
    public array $filters = [];
    #[Locked]
    public int $eventsPage = 1;
    #[Locked]
    public int $deliveriesPage = 1;
    #[Locked]
    public int $customerDeliveriesPage = 1;
    #[Locked]
    public string $customerState = 'attention';

    #[Locked]
    public ?int $eventId = null;
    #[Locked]
    public ?int $deliveryId = null;

    public static function canAccess(): bool
    {
        $user = auth('web')->user();

        return $user instanceof User && app(StaffNotificationOperationsAccess::class)->canDiagnose($user);
    }

    public function mount(): void { $this->actor(); }

    public function hydrate(): void { $this->actor(); }

    public function applyFilters(): void
    {
        $this->actor();
        abort_unless(count($this->draft) <= 8, 422);
        $draft = array_map(static fn ($value) => $value === '' ? null : $value, $this->draft);
        $validated = Validator::make(['draft' => $draft], [
            'draft' => ['array:from,to,type,channel,status,reason,event_id,delivery_id'],
            'draft.from' => ['nullable', 'date_format:Y-m-d'],
            'draft.to' => ['nullable', 'date_format:Y-m-d', ...(! empty($draft['from']) ? ['after_or_equal:draft.from'] : [])],
            'draft.type' => ['nullable', 'string', 'max:80', 'regex:/\A[a-z0-9._-]+\z/D'],
            'draft.channel' => ['nullable', 'string', 'max:40', 'regex:/\A[a-z0-9._-]+\z/D'],
            'draft.status' => ['nullable', 'string', Rule::in(array_keys(self::STATUSES))],
            'draft.reason' => ['nullable', 'string', Rule::in(array_column(StaffNotificationReason::cases(), 'value'))],
            'draft.event_id' => ['nullable', 'integer', 'min:1'],
            'draft.delivery_id' => ['nullable', 'integer', 'min:1'],
        ])->validate()['draft'];
        $filters = array_filter($validated, static fn ($value) => $value !== null && $value !== '');
        foreach (['event_id', 'delivery_id'] as $key) {
            if (isset($filters[$key])) {
                $filters[$key] = (int) $filters[$key];
            }
        }
        try {
            app(Diagnostics::class)->validateFilters($filters, 'events');
            app(Diagnostics::class)->validateFilters($filters, 'deliveries');
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['draft' => 'Недопустимые параметры фильтров.']);
        }
        $this->filters = $filters;
        $this->eventsPage = $this->deliveriesPage = 1;
        $this->eventId = $this->deliveryId = null;
    }

    public function paginateRows(mixed $kind, mixed $number): void
    {
        $this->actor();
        abort_unless(func_num_args() === 2 && in_array($kind, ['events', 'deliveries', 'customer'], true)
            && is_int($number) && $number >= 1 && $number <= 10000, 422);
        if ($kind === 'events') {
            $this->eventsPage = $number;
        } elseif ($kind === 'deliveries') {
            $this->deliveriesPage = $number;
        } else {
            $this->customerDeliveriesPage = $number;
        }
    }

    public function setCustomerState(mixed $state): void
    {
        $this->actor();
        abort_unless(is_string($state) && in_array($state, Diagnostics::CUSTOMER_STATES, true), 422);
        $this->customerState = $state;
        $this->customerDeliveriesPage = 1;
    }

    public function showEvent(mixed $id): void
    {
        $actor = $this->actor();
        abort_unless(func_num_args() === 1 && is_int($id) && $id > 0, 422);
        abort_if(app(Diagnostics::class)->eventDetail($id, $this->quarantine($actor)) === null, 404);
        $this->eventId = $id;
        $this->deliveryId = null;
    }

    public function showDelivery(mixed $id): void
    {
        $actor = $this->actor();
        abort_unless(func_num_args() === 1 && is_int($id) && $id > 0, 422);
        abort_if(app(Diagnostics::class)->deliveryDetail($id, $this->quarantine($actor)) === null, 404);
        $this->deliveryId = $id;
        $this->eventId = null;
    }

    public function refreshDiagnostics(): void
    {
        $this->actor();
    }

    public function closeDetail(): void
    {
        $this->actor();
        $this->eventId = $this->deliveryId = null;
    }

    protected function getViewData(): array
    {
        $actor = $this->actor();
        $includeQuarantine = $this->quarantine($actor);
        $diagnostics = app(Diagnostics::class);
        $detail = $this->deliveryId
            ? $diagnostics->deliveryDetail($this->deliveryId, $includeQuarantine)
            : ($this->eventId ? $diagnostics->eventDetail($this->eventId, $includeQuarantine) : null);

        return [
            'summary' => $diagnostics->summary($includeQuarantine),
            'configuration' => $diagnostics->configuration(),
            'events' => $diagnostics->events($this->filters, self::LIMIT, $this->eventsPage, $includeQuarantine),
            'deliveries' => $diagnostics->deliveries($this->filters, self::LIMIT, $this->deliveriesPage, $includeQuarantine),
            'customerSummary' => $diagnostics->customerDeliverySummary(),
            'customerDeliveries' => $diagnostics->customerDeliveries($this->customerState, self::LIMIT, $this->customerDeliveriesPage, $includeQuarantine),
            'detail' => $detail,
            'includeQuarantine' => $includeQuarantine,
            'statuses' => self::STATUSES,
            'reasons' => array_column(StaffNotificationReason::cases(), 'value'),
        ];
    }

    private function actor(): User
    {
        $user = auth('web')->user();
        abort_unless($user instanceof User, 401);
        $fresh = $user->fresh();
        abort_unless($fresh instanceof User && app(StaffNotificationOperationsAccess::class)->canDiagnose($fresh), 403);

        return $fresh;
    }

    private function quarantine(User $actor): bool
    {
        return app(StaffNotificationOperationsAccess::class)->canViewQuarantine($actor);
    }
}
