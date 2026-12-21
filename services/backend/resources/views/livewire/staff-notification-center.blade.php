<div
    class="fi-no-database relative shrink-0"
    data-unread-endpoint="{{ route('admin.staff-notifications.unread', [], false) }}"
    x-data="{
        count: @js($badge),
        expanded: false,
        interval: null,
        request: null,
        epoch: 0,
        blocked: false,
        init() {
            this.interval = window.setInterval(() => this.refreshBadge(), 30000)
        },
        destroy() {
            window.clearInterval(this.interval)
            this.request?.abort()
        },
        receiveCount(value) {
            if (! Number.isSafeInteger(value) || value < 0) return
            this.epoch++
            this.count = value
        },
        async refreshBadge() {
            if (document.visibilityState !== 'visible' || this.request || this.blocked) return
            const epoch = this.epoch
            const request = new AbortController()
            this.request = request
            const timeout = window.setTimeout(() => request.abort(), 8000)
            try {
                const response = await fetch(this.$el.dataset.unreadEndpoint, {
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                    cache: 'no-store',
                    signal: request.signal,
                })
                if (response.status === 401 || response.status === 403) {
                    this.receiveCount(0)
                    this.blocked = true
                    this.$dispatch('close-modal', { id: 'staff-notifications-center' })
                } else if (response.ok && epoch === this.epoch) {
                    const { count } = await response.json()
                    if (epoch === this.epoch) this.receiveCount(count)
                }
            } catch {
                // A failed count read does not affect the session or retry a mutation.
            } finally {
                window.clearTimeout(timeout)
                this.request = null
            }
        },
    }"
    x-on:staff-notification-count-updated.window="receiveCount($event.detail.count)"
    x-on:open-modal.window="if ($event.detail.id === 'staff-notifications-center') expanded = true"
    x-on:modal-closed.window="if ($event.detail.id === 'staff-notifications-center') { expanded = false; $refs.trigger.focus() }"
>
    <x-filament::icon-button
        :icon="\Filament\Support\Icons\Heroicon::OutlinedBell"
        :icon-alias="\Filament\View\PanelsIconAlias::TOPBAR_OPEN_DATABASE_NOTIFICATIONS_BUTTON"
        color="gray"
        icon-size="lg"
        label="Служебные уведомления"
        class="fi-topbar-database-notifications-btn"
        data-testid="staff-notifications-trigger"
        aria-haspopup="dialog"
        aria-controls="staff-notifications-center"
        x-bind:aria-expanded="expanded.toString()"
        x-ref="trigger"
        wire:click="openCenter"
        wire:loading.attr="disabled"
        wire:target="openCenter"
        x-bind:aria-label="count > 0 ? 'Служебные уведомления. Непрочитанных: ' + count : 'Служебные уведомления'"
    >
        <x-slot name="badge">
            <span x-cloak x-show="count > 0" aria-live="polite">
                <x-filament::badge size="xs">
                    <span x-text="count" data-testid="staff-notifications-count">{{ $badge }}</span>
                </x-filament::badge>
            </span>
        </x-slot>
    </x-filament::icon-button>

    <x-filament::modal
        id="staff-notifications-center"
        heading="Служебные уведомления"
        data-testid="staff-notifications-tray"
        slide-over
        sticky-header
        teleport="body"
        width="md"
    >
        <div class="space-y-4">
            <div class="flex flex-wrap gap-2">
                <x-filament::button
                    color="gray"
                    size="sm"
                    outlined
                    :aria-pressed="$unreadOnly ? 'true' : 'false'"
                    data-testid="staff-notifications-unread-filter"
                    wire:click="toggleUnread"
                    wire:loading.attr="disabled"
                >
                    {{ $unreadOnly ? 'Показать все' : 'Только непрочитанные' }}
                </x-filament::button>
                @if ($badge > 0)
                    <x-filament::button
                        color="gray"
                        size="sm"
                        outlined
                        data-testid="staff-notifications-read-all"
                        wire:click="markAllRead"
                        wire:loading.attr="disabled"
                    >
                        Отметить все прочитанными
                    </x-filament::button>
                @endif
            </div>
            @forelse ($notifications as $record)
                @php
                    $notification = \Filament\Notifications\Notification::fromDatabase($record);
                    $title = html_entity_decode((string) $notification->getTitle(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    $body = html_entity_decode((string) $notification->getBody(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                @endphp
                <article
                    wire:key="staff-notification-{{ $record->id }}"
                    class="space-y-2 rounded-lg border border-gray-200 p-3 dark:border-white/10"
                    style="overflow-wrap:anywhere"
                    data-testid="staff-notification-row"
                    data-notification-id="{{ $record->id }}"
                    data-unread="{{ $record->unread() ? 'true' : 'false' }}"
                >
                    <div class="flex flex-wrap items-center gap-2">
                        <x-filament::badge :color="$record->unread() ? 'primary' : 'gray'">
                            {{ $record->unread() ? 'Не прочитано' : 'Прочитано' }}
                        </x-filament::badge>
                        <span class="text-sm text-gray-600 dark:text-gray-400">{{ $record->data['category'] ?? 'Служебные' }}</span>
                        <time datetime="{{ $record->created_at->toIso8601String() }}" class="text-sm text-gray-600 dark:text-gray-400">
                            {{ $record->created_at->format('d.m.Y H:i') }}
                        </time>
                    </div>
                    <h3 class="font-semibold">{{ $title }}</h3>
                    @if (filled($body))
                        <p style="white-space:pre-wrap">{{ $body }}</p>
                    @endif
                    @if ($record->unread() || ($targetTypes[$record->type] ?? false))
                        <div class="flex flex-wrap gap-2">
                            @if ($record->unread())
                                <x-filament::button
                                    size="sm"
                                    color="gray"
                                    outlined
                                    data-testid="staff-notification-read"
                                    wire:click="markRead('{{ $record->id }}')"
                                    wire:loading.attr="disabled"
                                >
                                    Отметить прочитанным
                                </x-filament::button>
                            @endif
                            @if ($targetTypes[$record->type] ?? false)
                                <x-filament::button
                                    size="sm"
                                    color="gray"
                                    outlined
                                    data-testid="staff-notification-target"
                                    wire:click="openTarget('{{ $record->id }}')"
                                    wire:loading.attr="disabled"
                                >
                                    Открыть объект
                                </x-filament::button>
                            @endif
                        </div>
                    @endif
                </article>
            @empty
                <p data-testid="staff-notifications-empty" class="py-4 text-sm text-gray-600 dark:text-gray-400">
                    {{ $unreadOnly ? 'Нет непрочитанных уведомлений.' : 'У вас пока нет служебных уведомлений.' }}
                </p>
            @endforelse
            @if ($before !== null || $next !== null)
                <div class="flex flex-wrap gap-2">
                    @if ($before !== null)
                        <x-filament::button size="sm" color="gray" outlined wire:click="showLatest" wire:loading.attr="disabled">
                            К новым
                        </x-filament::button>
                    @endif
                    @if ($next !== null)
                        <x-filament::button size="sm" color="gray" outlined data-testid="staff-notifications-more" wire:click="showMore" wire:loading.attr="disabled">
                            Более ранние
                        </x-filament::button>
                    @endif
                </div>
            @endif
        </div>
    </x-filament::modal>
</div>
