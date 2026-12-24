<div
    class="fi-no-database relative shrink-0"
    data-unread-endpoint="{{ route('admin.staff-notifications.unread', [], false) }}"
    x-data="{
        count: @js($badge),
        modalId: 'staff-notifications-center',
        expanded: false,
        restoreTrayFocus: false,
        interval: null,
        request: null,
        unhook: null,
        unhookMorph: null,
        unhookMorphed: null,
        disposed: false,
        epoch: 0,
        blocked: null,
        retryAt: 0,
        init() {
            this.interval = window.setInterval(() => this.refreshBadge(), 30000)
            this.$nextTick(() => this.paintTrigger())
            // Livewire reconciles its badge in the snapshot independently of the event.
            this.$watch('$wire.badge', value => this.receiveCount(value))

            // Livewire handles the expiry prompt for its own requests. Redact this center
            // on a denied request that belongs solely to it, not to another panel action.
            this.unhook = window.Livewire.hook('request', ({ payload, fail }) => {
                fail(({ status }) => {
                    if (status !== 401 && status !== 403) return
                    const components = JSON.parse(payload).components
                    if (components.length === 1 && JSON.parse(components[0].snapshot).memo.id === this.$wire.$id) {
                        this.suspend(status)
                    }
                })
            })

            // A response already in flight when access was denied may still morph the tray.
            this.unhookMorph = window.Livewire.hook('morph.updating', ({ el, skip }) => {
                if (this.blocked && el.id === 'staff-notifications-history') skip()
            })
            this.unhookMorphed = window.Livewire.hook('morphed', ({ component }) => {
                if (component.id !== this.$wire.$id || ! this.restoreTrayFocus) return
                this.restoreTriggerFocus()
            })
        },
        destroy() {
            this.disposed = true
            this.unhook?.()
            this.unhookMorph?.()
            this.unhookMorphed?.()
            window.clearInterval(this.interval)
            this.request?.abort()
        },
        trigger() {
            return this.$el.querySelector('[data-staff-trigger]')
        },
        paintTrigger() {
            // This root owns the control. A Filament slot can lose descendant
            // Alpine bindings when Livewire morphs the surrounding component.
            const button = this.trigger()
            if (! button) return

            button.setAttribute('aria-expanded', String(this.expanded))
            button.setAttribute('aria-disabled', String(Boolean(this.blocked)))
            button.setAttribute('aria-label', this.blocked
                ? 'Служебные уведомления недоступны. Обновите страницу.'
                : (this.count > 0 ? 'Служебные уведомления. Непрочитанных: ' + this.count : 'Служебные уведомления'))

            const badge = button.querySelector('[data-staff-badge]')
            const label = badge?.querySelector('[data-staff-badge-value]')
            if (! label) return

            label.textContent = String(this.count)
            badge.hidden = this.count === 0
        },
        receiveCount(value) {
            if (this.blocked || this.disposed || ! Number.isSafeInteger(value) || value < 0) return
            this.epoch++
            this.count = value
            this.paintTrigger()
        },
        modalOpened() {
            this.restoreTrayFocus = false
            if (this.blocked) {
                this.$dispatch('close-modal', { id: this.modalId })
                return
            }
            this.expanded = true
            this.paintTrigger()
        },
        modalClosed(nativeClose = false) {
            if (! nativeClose && ! this.expanded) return
            this.expanded = false

            // Defer this change: the next normal Livewire request carries it.
            // A close must not compete with, cancel or repeat a pending mutation.
            if (! this.blocked && this.$wire.$get('opened') !== false) this.$wire.$set('opened', false, false)
            this.paintTrigger()

            const focused = document.activeElement
            this.restoreTrayFocus = focused === document.body || Boolean(this.trayContains(focused))
                || (this.restoreTrayFocus && focused === this.trigger())
            // A pending write can disable the selected row while Escape closes
            // the drawer. Restore synchronously, then after Alpine settles.
            if (this.restoreTrayFocus) this.restoreTriggerFocus()
            this.$nextTick(() => {
                if (this.restoreTrayFocus) this.restoreTriggerFocus()
            })
        },
        trayContains(element) {
            return document.getElementById(this.modalId)?.contains(element) ?? false
        },
        restoreTriggerFocus() {
            if (this.expanded || this.disposed) return
            const focused = document.activeElement
            if (focused === document.body || this.trayContains(focused)) this.trigger()?.focus()
        },
        guardTrayFocus(event) {
            if (! this.restoreTrayFocus || this.expanded || this.disposed) return
            if (event.target === this.trigger()) return
            this.restoreTrayFocus = false
            if (! this.trayContains(event.target)) return

            // Filament may finish activating its focus trap after a rapid close.
            // Keep focus on the opener without trapping focus outside this drawer.
            event.stopImmediatePropagation()
            window.queueMicrotask(() => this.restoreTriggerFocus())
        },
        suspend(status) {
            if (this.blocked || this.disposed) return
            this.blocked = status
            this.epoch++
            this.count = 0
            this.paintTrigger()
            window.clearInterval(this.interval)
            this.request?.abort()
            document.getElementById('staff-notifications-history')?.replaceChildren()
            this.$dispatch('close-modal', { id: this.modalId })
        },
        retryAfter(value) {
            const now = Date.now()
            const header = (value || '').trim()
            const deadline = /^\d+$/.test(header) ? now + Number(header) * 1000 : Date.parse(header)
            this.retryAt = Number.isNaN(deadline) ? now + 30000 : Math.max(now + 30000, deadline)
        },
        async refreshBadge() {
            if (document.visibilityState !== 'visible' || this.request || this.blocked || Date.now() < this.retryAt) return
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
                if (this.disposed || this.blocked) return

                if (response.status === 401 || response.status === 403) {
                    this.suspend(response.status)
                } else if (response.status === 419) {
                    this.suspend(419)
                    if (window.confirm('Срок действия страницы истёк. Обновить страницу?')) window.location.reload()
                } else if (response.status === 429) {
                    this.retryAfter(response.headers.get('Retry-After'))
                } else if (response.ok && epoch === this.epoch) {
                    const { count } = await response.json()
                    if (epoch === this.epoch && ! request.signal.aborted) this.receiveCount(count)
                }
            } catch {
                // Transport errors resume at the next normal tick; never retry a mutation.
            } finally {
                window.clearTimeout(timeout)
                this.request = null
            }
        },
    }"
    x-on:staff-notification-count-updated.window="receiveCount($event.detail.count)"
    x-on:click.capture="if (blocked && $event.target.closest?.('[data-staff-trigger]')) { $event.preventDefault(); $event.stopImmediatePropagation() }"
    x-on:x-modal-opened.document.capture="if ($event.detail.id === modalId) modalOpened()"
    x-on:focusin.window.capture="guardTrayFocus($event)"
    x-on:modal-closed.window="if ($event.detail.id === modalId) modalClosed(true)"
    x-on:close-modal-quietly.window="if ($event.detail.id === modalId) modalClosed()"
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
        aria-expanded="false"
        aria-disabled="false"
        data-staff-trigger
        wire:ignore
        wire:click="openCenter"
        wire:loading.attr="disabled"
        wire:target="openCenter"
    >
        <x-slot name="badge">
            <span data-staff-badge aria-live="polite" @if ($badge === 0) hidden @endif>
                <x-filament::badge size="xs">
                    <span data-staff-badge-value data-testid="staff-notifications-count">{{ $badge }}</span>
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
        <div id="staff-notifications-history" class="space-y-4" x-show="!blocked" x-bind:inert="Boolean(blocked)">
            <div class="flex flex-wrap gap-2">
                <x-filament::button
                    tag="a"
                    color="gray"
                    size="sm"
                    outlined
                    icon="heroicon-o-cog-6-tooth"
                    :href="\App\Filament\Pages\StaffNotificationPreferences::getUrl(panel: 'admin_sv')"
                    data-testid="staff-preferences-tray-link"
                >
                    Настройки уведомлений
                </x-filament::button>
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
                                    {{ $targetTypes[$record->type] }}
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
