<x-filament-panels::page>
    <div
        data-testid="staff-preferences"
        class="space-y-3"
        x-data="{
            error: '',
            unhook: null,
            init() {
                this.unhook = window.Livewire.hook('request', ({ payload, fail, succeed }) => {
                    let components
                    try { components = JSON.parse(payload).components } catch (_) { return }
                    const own = components.some(component => {
                        try {
                            return JSON.parse(component.snapshot).memo.id === this.$wire.$id
                                && component.calls.some(call => ['setEvent', 'setChannel'].includes(call.method))
                        } catch (_) { return false }
                    })
                    if (!own) return
                    this.error = ''
                    succeed(() => { this.error = '' })
                    fail(({ status, preventDefault }) => {
                        if (status === 401 || status === 419) {
                            this.error = 'Сохранение не подтверждено. Восстановите сеанс и повторите изменение вручную.'
                        } else if (status === 403) {
                            this.error = 'Доступ к настройке изменился. Обновите страницу.'
                        } else if (status === 429) {
                            this.error = 'Слишком много запросов. Повторите изменение позже вручную.'
                        } else {
                            this.error = 'Сохранение не подтверждено сервером. Проверьте связь и актуальное состояние перед повтором.'
                        }
                        // 401/419/503 обрабатывает штатное восстановление сессии.
                        // Не закрываем форму и не повторяем мутацию автоматически.
                        if (components.length === 1 && ![401, 419, 503].includes(status)) preventDefault()
                    })
                })
            },
            destroy() { this.unhook?.() },
        }"
    >
        <p class="text-sm text-gray-600 dark:text-gray-400">
            Управляйте только своими уведомлениями. Выключение события сохраняет настройки его каналов и ранее полученные уведомления.
        </p>

        <div x-cloak x-show="error" x-text="error" role="alert" data-testid="staff-preferences-error"
             class="rounded-lg border border-danger-300 p-3 text-sm text-danger-700 dark:border-danger-500/40 dark:text-danger-400"></div>

        <div wire:loading role="status" aria-live="polite" class="text-sm text-gray-600 dark:text-gray-400">
            Сохранение…
        </div>

        @if ($staffPushAvailable)
            <x-filament::section heading="Push на этом устройстве">
                <div wire:ignore data-staff-push data-url="{{ route('admin.staff-push.status', absolute: false) }}"
                     data-resolve="{{ route('admin.staff-push.resolve', absolute: false) }}" class="space-y-3">
                    <p class="text-sm text-gray-600 dark:text-gray-400">Отдельное разрешение браузера для админки. Выберите нужные события ниже.</p>
                    <p data-push-status role="status" aria-live="polite" class="text-sm">Проверка…</p>
                    <div class="flex flex-wrap gap-2">
                        <x-filament::button type="button" data-push-action="subscribe" disabled>Подключить устройство</x-filament::button>
                        <x-filament::button type="button" data-push-action="revoke" color="gray" disabled>Отключить устройство</x-filament::button>
                        <x-filament::button type="button" data-push-action="all" color="gray" disabled>Отключить все устройства</x-filament::button>
                    </div>
                </div>
            </x-filament::section>
        @endif

        <fieldset wire:loading.attr="disabled" class="min-w-0 space-y-3" aria-label="Персональные подписки">
            @forelse ($categories as $category => $events)
                <x-filament::section :heading="$category">
                    <div class="grid gap-3 xl:grid-cols-2">
                        @foreach ($events as $code => $event)
                            <article wire:key="staff-preferences-event-{{ $code }}" data-testid="staff-preferences-card-{{ $code }}"
                                     class="space-y-2 rounded-lg border border-gray-200 p-3 dark:border-white/10">
                                <header>
                                    <h2 class="font-semibold">{{ $event['title'] }}</h2>
                                    @if (filled($event['description']))
                                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $event['description'] }}</p>
                                    @endif
                                </header>

                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <span class="text-sm font-medium">Подписка на событие</span>
                                    <x-filament::button type="button" size="sm"
                                        :color="$event['enabled'] ? 'primary' : 'gray'"
                                        :outlined="! $event['enabled']"
                                        role="switch" aria-label="Подписка на событие: {{ $event['title'] }}"
                                        aria-checked="{{ $event['enabled'] ? 'true' : 'false' }}"
                                        data-testid="staff-preferences-event-{{ $code }}"
                                        :wire:click="'setEvent('.\Illuminate\Support\Js::from($code)->toHtml().', '.($event['enabled'] ? 'false' : 'true').')'"
                                    >
                                        {{ $event['enabled'] ? 'Включено' : 'Выключено' }}
                                    </x-filament::button>
                                </div>

                                <div class="space-y-2 border-t border-gray-200 pt-2 dark:border-white/10">
                                    @foreach ($event['channels'] as $channel => $metadata)
                                        <div wire:key="staff-preferences-channel-{{ hash('sha256', $code.':'.$channel) }}" class="space-y-1">
                                            <div class="flex flex-wrap items-center justify-between gap-2">
                                                <span class="text-sm font-medium">{{ $metadata['label'] }}</span>
                                                <x-filament::button type="button" size="sm"
                                                    :color="$metadata['enabled'] ? 'primary' : 'gray'"
                                                    :outlined="! $metadata['enabled']"
                                                    :disabled="! $event['enabled']"
                                                    role="switch" aria-label="{{ $metadata['label'] }}: {{ $event['title'] }}"
                                                    aria-checked="{{ $metadata['enabled'] ? 'true' : 'false' }}"
                                                    data-testid="staff-preferences-channel-{{ $code }}-{{ $channel }}"
                                                    :wire:click="'setChannel('.\Illuminate\Support\Js::from($code)->toHtml().', '.\Illuminate\Support\Js::from($channel)->toHtml().', '.($metadata['enabled'] ? 'false' : 'true').')'"
                                                >
                                                    {{ $metadata['enabled'] ? 'Включено' : 'Выключено' }}
                                                </x-filament::button>
                                            </div>
                                            @unless ($metadata['system_available'])
                                                <p class="text-xs text-gray-600 dark:text-gray-400"
                                                   data-testid="staff-preferences-system-{{ $channel }}">
                                                    Канал выключен системой. Ваша настройка сохранится.
                                                </p>
                                            @endunless
                                        </div>
                                    @endforeach
                                    @if (! $event['enabled'])
                                        <p class="text-sm text-gray-600 dark:text-gray-400">
                                            Событие выключено. Каналы не доставляют уведомления, сохранённые предпочтения не изменились.
                                        </p>
                                    @endif
                                </div>
                            </article>
                        @endforeach
                    </div>
                </x-filament::section>
            @empty
                <x-filament::section>
                    <p class="text-sm text-gray-600 dark:text-gray-400">
                        Нет доступных событий. При изменении ваших полномочий список обновится.
                    </p>
                </x-filament::section>
            @endforelse
        </fieldset>
    </div>
</x-filament-panels::page>
