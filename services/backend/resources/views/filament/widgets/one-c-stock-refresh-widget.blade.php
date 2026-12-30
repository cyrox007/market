<x-filament-widgets::widget class="fi-one-c-stock-refresh-widget">
    <x-filament::section
        heading="Цены и остатки из 1С"
        description="Автоматическая сверка существующих товаров и торговых предложений; новые карточки не импортируются."
    >
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <p class="text-sm text-gray-700 dark:text-gray-300">
                    Позиций с кодом 1С: <strong>{{ $positionsWithExternalId }}</strong>
                </p>
                <p class="mt-2 text-sm text-gray-700 dark:text-gray-300">
                    Автоматическое обновление:
                    <strong>{{ $autoRefresh['enabled'] ? (! $autoRefresh['ready'] ? 'Требуется миграция' : ($autoRefresh['configuration_ready'] ? 'Включено' : 'Проверьте HTTPS и кэш блокировок')) : 'Выключено' }}</strong>
                    · не более {{ $autoRefresh['batch_size'] }} позиций за минуту.
                    @if($autoRefresh['bulk_enabled']) Пакетный режим. @elseif($autoRefresh['price_enabled']) Ограниченный поштучный режим. @endif
                    Базовые цены: {{ $autoRefresh['price_enabled'] ? 'включены' : 'выключены' }}.
                </p>
                @if($autoRefresh['ready'])
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                        Ожидают обновления: {{ $autoRefresh['due'] }} · требуют повтора: {{ $autoRefresh['failed'] }}.
                        Неизвестный код склада: {{ $autoRefresh['unknown_warehouse'] }} (проверьте сопоставление).
                        Частичный снимок (старые отсутствующие строки сохранены): {{ $autoRefresh['partial_positions'] }}. Успешно проверены хотя бы раз: {{ $autoRefresh['successful_positions'] }}.
                        @if($autoRefresh['price_enabled'])
                            Цена: ручная блокировка {{ $autoRefresh['price_locked'] }}, конфликт источника {{ $autoRefresh['price_conflicts'] }}, неизвестна {{ $autoRefresh['price_unknown'] }}.
                        @endif
                    </p>
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                        Последняя попытка (время сервера): {{ $autoRefresh['last_attempt'] ?? 'Не было' }} · последняя успешная позиция: {{ $autoRefresh['last_success'] ?? 'Не было' }}.
                        Полный проход — не быстрее {{ ceil($positionsWithExternalId / $autoRefresh['batch_size']) }} мин. при непрерывной работе; это не гарантия свежести всех товаров.
                    </p>
                @endif
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                    Названия, описания, категории, характеристики, фото, вариативность, старые и персональные цены автоматическим запуском не изменяются. @if($autoRefresh['bulk_enabled'] || $autoRefresh['price_enabled']) Кнопка ниже запланирует новый пакетный проход; ошибки сохраняют установленный интервал повтора. @else Кнопка ниже — прежнее отдельное ручное обновление только остатков. @endif
                </p>
            </div>

            <x-filament::button
                color="primary"
                icon="heroicon-o-arrow-path"
                wire:click="refreshAllStocks"
                wire:confirm="{{ ($autoRefresh['bulk_enabled'] || $autoRefresh['price_enabled']) ? 'Запланировать ограниченную сверку всех связанных товаров?' : 'Поставить обновление остатков всех товаров в очередь?' }}"
                :disabled="($autoRefresh['bulk_enabled'] || $autoRefresh['price_enabled']) && ! $autoRefresh['enabled']"
            >
                {{ ($autoRefresh['bulk_enabled'] || $autoRefresh['price_enabled']) ? 'Обновить все связанные товары' : 'Обновить все остатки' }}
            </x-filament::button>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
