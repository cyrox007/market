<x-filament-panels::page>
    <div wire:poll.visible.10s="refreshMessages" class="space-y-4">
        @php($contact = $this->contactDetails())
        <x-filament::section heading="Клиент" compact>
            <div class="space-y-2" data-testid="support-client-identity">
                <x-filament::badge :color="$contact['type'] === 'Покупатель' ? 'success' : ($contact['type'] === 'Гость' ? 'warning' : 'gray')">{{ $contact['type'] }}</x-filament::badge>
                @if($contact['account_id'])<p class="text-sm text-gray-500">Аккаунт № {{ $contact['account_id'] }}</p>@endif
                <p class="font-semibold" style="overflow-wrap:anywhere">{{ $contact['name'] ?: 'Имя не указано' }}</p>
                @if($contact['email'])<p class="text-sm" style="overflow-wrap:anywhere">Email: {{ $contact['email'] }} <span class="text-gray-500">({{ $contact['email_verified'] ? 'подтверждён' : 'не подтверждён' }})</span></p>@else<p class="text-sm text-gray-500">Email не указан.</p>@endif
                @if($contact['phone'])<p class="text-sm" style="overflow-wrap:anywhere">Телефон: {{ $contact['phone'] }}</p>@endif
                @if($contact['type'] === 'Гость')<p class="text-xs text-gray-500">Контакты указаны гостем, личность не подтверждена.</p>@endif
            </div>
        </x-filament::section>
        <x-filament::section heading="Состояние обращения" compact>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="space-y-2">
                    <x-filament::badge :color="match($record->state) {'new'=>'warning','in_progress'=>'success','closed'=>'gray','spam'=>'danger',default=>'gray'}">
                        {{ \App\Filament\Resources\SupportConversations\SupportConversationResource::labels()[$record->state] ?? 'Неизвестно' }}
                    </x-filament::badge>
                    @if($record->review_required)<p class="text-sm text-warning-600 dark:text-warning-400">Требуется ручная проверка. Признаки не доказывают мошенничество.</p>@endif
                    @if($record->purged_at)<p class="text-sm text-gray-600 dark:text-gray-400">Подтверждённое спам-содержимое очищено после карантина. Разметку можно исправить, текст восстановить нельзя.</p>@endif
                    @if(in_array($record->state, ['new','in_progress'], true) && !$this->canWork())<p class="text-sm text-gray-600 dark:text-gray-400">Обращение обрабатывает другой менеджер или у вас нет права ответа.</p>@endif
                </div>
                <div class="flex flex-wrap gap-2">
                    @if($this->canWork())
                        @if($record->assigned_to !== auth()->id())<x-filament::button wire:click="take" size="sm">Взять в работу</x-filament::button>@endif
                        <x-filament::button wire:click="close" color="gray" size="sm">Закрыть</x-filament::button>
                    @endif
                    @can('moderate', $record)
                        @if($record->trainingSample?->spam !== true)
                            <x-filament::button wire:click="spam" wire:confirm="Переместить обращение в карантин и учесть метку спама?" color="danger" size="sm">В спам</x-filament::button>
                        @endif
                        @if($record->trainingSample?->spam !== false)
                            <x-filament::button wire:click="notSpam" color="gray" size="sm" tooltip="Учесть нормальное обращение или снять ложную метку">Не спам</x-filament::button>
                        @endif
                    @endcan
                    <x-filament::button wire:click="refreshMessages" color="gray" outlined size="sm">Обновить</x-filament::button>
                </div>
            </div>
            @error('state') <p role="alert" class="mt-2 text-sm text-danger-600">{{ $message }}</p> @enderror
        </x-filament::section>
        <x-filament::section heading="Переписка">
            <div class="flex flex-wrap gap-2 mb-4">
                <x-filament::button wire:click="more" color="gray" outlined size="sm">Предыдущие сообщения</x-filament::button>
                @if($before)<x-filament::button wire:click="latest" color="gray" outlined size="sm">Последние сообщения</x-filament::button>@endif
            </div>
            <div class="space-y-3" aria-label="Переписка">
                @forelse($this->messages() as $message)
                    <article wire:key="support-message-{{ $message->id }}" class="max-w-3xl space-y-2 rounded-lg border border-gray-200 p-4 dark:border-white/10 {{ $message->author === 'manager' ? 'ml-auto bg-gray-50 dark:bg-white/5' : 'bg-white dark:bg-gray-900' }}">
                        <div class="flex flex-wrap items-center justify-between gap-2"><p class="font-semibold text-sm">{{ $message->author === 'manager' ? 'Менеджер' : ($message->sender_id !== null ? 'Покупатель' : ($record->owner_id !== null ? 'Гость (до входа)' : $contact['type'])) }}</p><time class="text-xs text-gray-500" datetime="{{ $message->created_at->toIso8601String() }}">{{ $message->created_at->format('d.m.Y H:i') }}</time></div>
                        <p class="whitespace-pre-wrap text-sm" style="overflow-wrap:anywhere">{{ $message->body }}</p>
                        @if($message->risk_reasons)<p class="text-xs text-warning-600 dark:text-warning-400">Сигналы проверки: {{ implode(', ', array_map(fn ($reason) => ['frequent_messages'=>'частые сообщения','repeated_messages'=>'повторы','many_links'=>'много ссылок','unsolicited_promotion'=>'признаки рекламы','fraud_warning'=>'подозрительное требование','learned_risk'=>'статистическая оценка'][$reason] ?? 'прочий признак', $message->risk_reasons)) }}</p>@endif
                    </article>
                @empty
                    <p class="text-sm text-gray-500">Сообщений нет.</p>
                @endforelse
            </div>
        </x-filament::section>
        @if($this->canWork())
            <x-filament::section heading="Ответ покупателю">
                <form wire:submit="reply" class="space-y-3">
                    <label class="block text-sm font-medium" for="support-reply">Ответ менеджера</label>
                    <x-filament::input.wrapper>
                        <textarea id="support-reply" wire:model="body" maxlength="2000" class="fi-fo-textarea block w-full resize-y bg-transparent px-3 py-2 text-sm outline-none" rows="4"></textarea>
                    </x-filament::input.wrapper>
                    @error('body') <p role="alert" class="text-sm text-danger-600">{{ $message }}</p> @enderror
                    @error('nonce') <p role="alert" class="text-sm text-danger-600">{{ $message }}</p> @enderror
                    <x-filament::button type="submit" wire:loading.attr="disabled">Отправить</x-filament::button>
                </form>
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>
