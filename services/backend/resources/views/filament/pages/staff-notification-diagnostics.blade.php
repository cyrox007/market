<x-filament-panels::page>
    <div class="space-y-6" data-testid="staff-diagnostics">
        <p class="text-sm text-gray-600 dark:text-gray-400">
            Данные отражают сохранённые события и состояния доставок, а не проверку подключения SMTP.
            Принятие письма транспортом не подтверждает доставку в почтовый ящик.
        </p>

        <x-filament::section heading="Состояние системы">
            <dl class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ([
                    'events_pending' => 'События ожидают обработки',
                    'events_deferred' => 'События ожидают повтора',
                    'events_processed' => 'Обработанные события',
                    'events_failed' => 'Ошибки событий',
                    'oldest_pending_seconds' => 'Возраст старейшей ожидающей операции, сек.',
                    'deliveries_pending' => 'Доставки ожидают обработки',
                    'oldest_delivery_pending_seconds' => 'Возраст старейшей ожидающей доставки, сек.',
                    'deliveries_sent_24h' => 'Приняты транспортом за сутки',
                    'deliveries_deferred' => 'Доставки ожидают повтора',
                    'deliveries_active_lease' => 'Активные операции',
                    'deliveries_expired_lease' => 'Просроченные операции',
                    'deliveries_failed' => 'Окончательные ошибки',
                    'deliveries_exhausted' => 'Исчерпаны попытки',
                    'deliveries_skipped' => 'Пропущенные доставки',
                    'deliveries_uncertain' => 'Неопределённый результат',
                    'deliveries_sent' => 'Всего принято транспортом',
                ] as $key => $label)
                    <div class="min-w-0 rounded-lg border border-gray-200 p-3 dark:border-white/10">
                        <dt class="text-sm text-gray-600 dark:text-gray-400">{{ $label }}</dt>
                        <dd class="text-xl font-semibold" data-testid="staff-diagnostics-count-{{ $key }}">{{ $summary[$key] ?? '—' }}</dd>
                    </div>
                @endforeach
            </dl>
            <p class="mt-4 text-sm">
                Восстановление по расписанию: {{ ($configuration['recovery_enabled'] ?? false) ? 'включено' : 'выключено' }}.
                Системное разрешение Email: {{ ($configuration['mail_active'] ?? false) ? 'включено' : 'выключено' }}.
            </p>
            <dl class="mt-4 grid grid-cols-1 gap-2 text-sm sm:grid-cols-2">
                @foreach (['queue_connection' => 'Подключение очереди', 'queue_driver' => 'Драйвер очереди', 'queue_size' => 'Размер общей очереди', 'queue_retry_after' => 'retry_after, сек.', 'worker_timeout' => 'Тайм-аут штатного воркера, сек.', 'delivery_timeout' => 'Тайм-аут доставки, сек.', 'lease_seconds' => 'Lease, сек.', 'unique_seconds' => 'Уникальность задания, сек.', 'smtp_operation_timeout' => 'Лимит SMTP на операцию, сек.', 'attempt_limit' => 'Максимум попыток', 'worker_state' => 'Состояние воркера', 'scheduler_state' => 'Состояние планировщика'] as $key => $label)
                    <div class="min-w-0 break-words"><dt class="text-gray-600 dark:text-gray-400">{{ $label }}</dt><dd>{{ $configuration[$key] ?? 'Неизвестно' }}</dd></div>
                @endforeach
            </dl>
            @foreach (($configuration['warnings'] ?? []) as $warning)
                <p class="mt-2 text-sm text-warning-600 dark:text-warning-400">{{ $warning }}</p>
            @endforeach
            <div class="mt-4 space-y-3 rounded-lg border border-gray-200 p-3 dark:border-white/10" data-testid="staff-diagnostics-last-recovery">
                @php($recovery = $summary['last_recovery'] ?? [])
                @php($result = $recovery['result'] ?? 'unknown')
                <h3 class="font-semibold">Последний сохранённый результат восстановления</h3>
                <p class="text-sm" data-testid="staff-diagnostics-recovery-result">
                    {{ match ($result) { 'completed' => 'Штатно завершён', 'partial' => 'Частично выполнено', 'error' => 'Ошибка цикла', default => 'Нет достоверных данных' } }}
                    @if (isset($recovery['finished_at'])) · {{ $recovery['finished_at'] }} @endif
                </p>
                <dl class="grid grid-cols-1 gap-2 text-sm sm:grid-cols-2 lg:grid-cols-3">
                    @foreach (['events_selected' => 'Выбрано событий', 'deliveries_selected' => 'Выбрано доставок', 'dispatch_initiated' => 'Инициировано постановок', 'dispatch_errors' => 'Ошибки постановки', 'skipped' => 'Пропущено', 'quarantined' => 'Карантин', 'deferred' => 'Отложено без постановки'] as $key => $label)
                        <div><dt class="text-gray-600 dark:text-gray-400">{{ $label }}</dt><dd class="font-semibold" data-testid="staff-diagnostics-recovery-{{ $key }}">{{ $recovery[$key] ?? 'Неизвестно' }}</dd></div>
                    @endforeach
                </dl>
                @if (isset($recovery['deliveries']) && !isset($recovery['dispatch_initiated']))
                    <p class="text-sm">Старый формат: инициировано постановок без зафиксированного исключения — {{ $recovery['deliveries'] }}.</p>
                @endif
                @if (($recovery['reason_code'] ?? null) === 'queue_dispatch_failed')
                    <p class="text-sm text-warning-600 dark:text-warning-400">Не удалось обратиться к очереди. Необработанные доставки сохранены.</p>
                @elseif (($recovery['reason_code'] ?? null) === 'queue_driver_unavailable')
                    <p class="text-sm text-warning-600 dark:text-warning-400">Асинхронный драйвер очереди недоступен. Необработанные доставки сохранены.</p>
                @endif
                <p class="text-sm text-gray-600 dark:text-gray-400">Инициированные постановки не гарантируют создание новых заданий: Laravel Queue может подавить дубликаты. Результат цикла не подтверждает доставку уведомлений.</p>
            </div>
            @if (! $includeQuarantine)
                <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">
                    Для просмотра отдельных операций с неопределённым результатом требуется дополнительное разрешение.
                </p>
            @endif
        </x-filament::section>

        <x-filament::section heading="Покупательские доставки — новый контур" data-testid="customer-delivery-diagnostics">
            <p class="text-sm text-gray-600 dark:text-gray-400">Состояния доставки покупательских писем, включая обязательные подтверждения заказа и отмены. Прежние письма вне нового контура здесь не учитываются. Принятие транспортом не означает получение покупателем.</p>
            <dl class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                @foreach (['mandatory_attention' => 'Обязательные письма не приняты транспортом', 'pending' => 'Ожидают обработки', 'deferred' => 'Ожидают повтора', 'active_lease' => 'Активные операции', 'expired_lease' => 'Просроченные операции', 'failed' => 'Окончательные ошибки', 'uncertain' => 'Неопределённый результат', 'skipped' => 'Пропущено', 'sent' => 'Принято транспортом', 'oldest_pending_seconds' => 'Возраст старейшей ожидающей операции, сек.'] as $key => $label)
                    <div class="min-w-0 rounded-lg border border-gray-200 p-3 dark:border-white/10"><dt class="text-sm">{{ $label }}</dt><dd class="text-xl font-semibold" data-testid="customer-diagnostics-count-{{ $key }}">{{ $customerSummary[$key] ?? '—' }}</dd></div>
                @endforeach
            </dl>
            <p class="mt-3 text-sm">Восстановление покупательской очереди: {{ config('customer_notifications.recovery_enabled') ? 'включено' : 'выключено' }}. Ожидающие операции восстанавливаются штатным планировщиком; неопределённые результаты автоматически не пересылаются. Проверяйте транспорт до любого эксплуатационного решения.</p>
            @if (!$includeQuarantine)<p class="text-sm text-gray-600 dark:text-gray-400">Детали неопределённых покупательских доставок требуют дополнительного разрешения.</p>@endif
            <div class="mt-3 flex flex-wrap gap-2" aria-label="Состояние покупательской доставки">
                @foreach (['attention' => 'Требуют внимания', 'all' => 'Все', 'failed' => 'Ошибки', 'uncertain' => 'Неопределённые', 'pending' => 'Ожидают', 'sent' => 'Приняты'] as $value => $label)
                    @if ($value !== 'uncertain' || $includeQuarantine)
                        <x-filament::button size="sm" type="button" :color="$customerState === $value ? 'primary' : 'gray'" wire:click="setCustomerState('{{ $value }}')">{{ $label }}</x-filament::button>
                    @endif
                @endforeach
            </div>
            <div class="mt-3 space-y-3" data-testid="customer-diagnostics-deliveries">
                @forelse ($customerDeliveries as $row)
                    <article wire:key="customer-diagnostic-{{ $row['id'] }}" data-testid="customer-diagnostics-row-{{ $row['id'] }}" class="min-w-0 space-y-2 rounded-lg border border-gray-200 p-3 dark:border-white/10">
                        <div class="flex flex-wrap justify-between gap-2"><h3 class="font-semibold">#{{ $row['id'] }} · {{ $row['type'] }}</h3><x-filament::badge color="gray">{{ $statuses[$row['status']] ?? 'Неизвестно' }}</x-filament::badge></div>
                        @if ($row['mandatory'])<p class="text-sm font-medium">Обязательное подтверждение заказа/отмены</p>@endif
                        <dl class="grid grid-cols-1 gap-x-4 gap-y-1 text-sm sm:grid-cols-2">
                            @foreach (['event_id' => 'ID события', 'channel' => 'Канал', 'attempts' => 'Попыток', 'reason' => 'Код причины', 'created_at' => 'Создано', 'available_at' => 'Следующая попытка', 'lease_until' => 'Операция до', 'sent_at' => 'Принято транспортом'] as $field => $label)
                                @if (isset($row[$field]))<div class="min-w-0 break-words"><dt class="text-gray-600 dark:text-gray-400">{{ $label }}</dt><dd>{{ $row[$field] }}</dd></div>@endif
                            @endforeach
                        </dl>
                    </article>
                @empty<p>Нет покупательских доставок по заданным условиям.</p>@endforelse
                <div class="flex flex-wrap items-center gap-2" aria-label="Страницы покупательских доставок">
                    <x-filament::button size="sm" color="gray" :disabled="$customerDeliveries->onFirstPage()" wire:click="paginateRows('customer', {{ max(1, $customerDeliveries->currentPage() - 1) }})">Назад</x-filament::button>
                    <span class="text-sm">Страница {{ $customerDeliveries->currentPage() }} из {{ $customerDeliveries->lastPage() }} · Всего {{ $customerDeliveries->total() }}</span>
                    <x-filament::button size="sm" color="gray" :disabled="!$customerDeliveries->hasMorePages() || $customerDeliveries->currentPage() >= 10000" wire:click="paginateRows('customer', {{ $customerDeliveries->currentPage() + 1 }})">Далее</x-filament::button>
                </div>
            </div>
        </x-filament::section>

        <x-filament::section heading="Фильтры">
            <form wire:submit="applyFilters" class="space-y-4">
                @error('draft')<p role="alert" class="text-sm text-danger-600">{{ $message }}</p>@enderror
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    @foreach ([
                        'from' => ['С даты', 'date'],
                        'to' => ['По дату', 'date'],
                        'type' => ['Тип события', 'text'],
                        'channel' => ['Канал', 'text'],
                        'status' => ['Состояние', 'text'],
                        'reason' => ['Код причины', 'text'],
                        'event_id' => ['ID события', 'number'],
                        'delivery_id' => ['ID доставки', 'number'],
                    ] as $key => [$label, $type])
                        <div class="space-y-1">
                            <label for="staff-diag-filter-{{ $key }}" class="text-sm font-medium">{{ $label }}</label>
                            <x-filament::input.wrapper>
                                @if (in_array($key, ['status', 'reason'], true))
                                    <x-filament::input.select id="staff-diag-filter-{{ $key }}" data-testid="staff-diagnostics-filter-{{ $key }}" wire:model="draft.{{ $key }}">
                                        <option value="">Все</option>
                                        @foreach ($key === 'status' ? $statuses : array_combine($reasons, $reasons) as $value => $option)
                                            <option value="{{ $value }}">{{ $option }}</option>
                                        @endforeach
                                    </x-filament::input.select>
                                @else
                                    <x-filament::input id="staff-diag-filter-{{ $key }}" data-testid="staff-diagnostics-filter-{{ $key }}"
                                        :type="$type" wire:model="draft.{{ $key }}" />
                                @endif
                            </x-filament::input.wrapper>
                            @error('draft.'.$key)<p class="text-sm text-danger-600" role="alert">{{ $message }}</p>@enderror
                        </div>
                    @endforeach
                </div>
                <x-filament::button type="submit" data-testid="staff-diagnostics-apply">Применить фильтры</x-filament::button>
                <x-filament::button type="button" color="gray" wire:click="refreshDiagnostics" data-testid="staff-diagnostics-refresh">Обновить</x-filament::button>
            </form>
            <p wire:loading role="status" aria-live="polite" class="mt-3 text-sm text-gray-600 dark:text-gray-400">Загрузка…</p>
        </x-filament::section>

        @foreach (['events' => ['События', $events], 'deliveries' => ['Доставки', $deliveries]] as $kind => [$heading, $paginator])
            <x-filament::section :heading="$heading">
                <div class="space-y-3" data-testid="staff-diagnostics-{{ $kind }}">
                    @forelse ($paginator as $row)
                        <article wire:key="diag-{{ $kind }}-{{ $row['id'] }}" data-testid="staff-diagnostics-{{ $kind }}-row-{{ $row['id'] }}"
                            class="min-w-0 space-y-2 rounded-lg border border-gray-200 p-3 dark:border-white/10">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <h3 class="font-semibold">#{{ $row['id'] }} · {{ $row['type'] ?? $row['channel'] ?? '—' }}</h3>
                                <x-filament::badge color="gray">{{ $statuses[$row['status'] ?? ''] ?? 'Неизвестно' }}</x-filament::badge>
                            </div>
                            <dl class="grid grid-cols-1 gap-x-4 gap-y-1 text-sm sm:grid-cols-2">
                                @foreach (['event_id' => 'ID события', 'channel' => 'Канал', 'attempts' => 'Попыток', 'reason' => 'Код причины', 'reason_label' => 'Причина', 'available_at' => 'Следующая попытка', 'created_at' => 'Создано'] as $field => $label)
                                    @if (isset($row[$field]))
                                        <div class="min-w-0 break-words"><dt class="text-gray-600 dark:text-gray-400">{{ $label }}</dt><dd>{{ $row[$field] }}</dd></div>
                                    @endif
                                @endforeach
                            </dl>
                            <x-filament::button type="button" size="sm" color="gray"
                                :wire:click="($kind === 'events' ? 'showEvent' : 'showDelivery').'('.((int) $row['id']).')'"
                                data-testid="staff-diagnostics-{{ $kind }}-detail-{{ $row['id'] }}">Подробнее</x-filament::button>
                        </article>
                    @empty
                        <p>Нет записей по заданным условиям.</p>
                    @endforelse
                    <div class="flex flex-wrap items-center gap-2" aria-label="Страницы {{ $heading }}">
                        <x-filament::button size="sm" type="button" color="gray" :disabled="$paginator->onFirstPage()"
                            wire:click="paginateRows('{{ $kind }}', {{ max(1, $paginator->currentPage() - 1) }})">Назад</x-filament::button>
                        <span class="text-sm">Страница {{ $paginator->currentPage() }} из {{ $paginator->lastPage() }} · Всего {{ $paginator->total() }}</span>
                        <x-filament::button size="sm" type="button" color="gray" :disabled="! $paginator->hasMorePages() || $paginator->currentPage() >= 10000"
                            wire:click="paginateRows('{{ $kind }}', {{ $paginator->currentPage() + 1 }})">Далее</x-filament::button>
                    </div>
                </div>
            </x-filament::section>
        @endforeach

        @if ($detail)
            <x-filament::section heading="Сохранённые сведения об операции">
                <div class="space-y-3" data-testid="staff-diagnostics-detail">
                    <dl class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        @foreach ([
                            'id' => 'ID', 'event_id' => 'ID события', 'notification_id' => 'ID уведомления',
                            'type' => 'Тип события', 'channel' => 'Канал',
                            'attempts' => 'Попыток', 'reason' => 'Код причины', 'reason_label' => 'Причина', 'reason_at' => 'Время причины',
                            'created_at' => 'Создано', 'registered_at' => 'Зарегистрировано', 'processed_at' => 'Обработано',
                            'available_at' => 'Следующая попытка', 'lease_until' => 'Lease до', 'attempt_started_at' => 'Начало попытки',
                            'sent_at' => 'Принято транспортом', 'skipped_at' => 'Пропущено', 'failed_at' => 'Ошибка',
                            'uncertain_at' => 'Неопределённый результат',
                        ] as $field => $label)
                            @if (isset($detail[$field]))
                                <div class="min-w-0 break-words"><dt class="text-sm text-gray-600 dark:text-gray-400">{{ $label }}</dt><dd>{{ $detail[$field] }}</dd></div>
                            @endif
                        @endforeach
                    </dl>
                    <x-filament::button type="button" color="gray" wire:click="closeDetail" data-testid="staff-diagnostics-close-detail">Закрыть сведения</x-filament::button>
                </div>
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>
