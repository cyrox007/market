<x-filament-panels::page>
    <div wire:poll.visible.10s="refreshMessages" class="space-y-4">
        @php($workspace = $this->queueContext())
        <div class="support-workspace-tabs" aria-label="Очереди обращений">
            @foreach($workspace['tabs'] as $key => $label)
                <a class="support-workspace-tab {{ $workspace['active']===$key ? 'is-active' : '' }}" href="{{ \App\Filament\Resources\SupportConversations\SupportConversationResource::getUrl('index',['activeTab'=>$key]) }}" @if($workspace['active']===$key) aria-current="page" @endif>{{ $label }} <span>{{ $workspace['counts'][$key] ?? 0 }}</span></a>
            @endforeach
        </div>
        <a class="support-workspace-back text-sm font-medium underline" href="{{ \App\Filament\Resources\SupportConversations\SupportConversationResource::getUrl('index',['activeTab'=>$workspace['active']]) }}">← К списку обращений</a>
        <div class="support-workspace-grid">
            <aside class="support-workspace-nav" aria-label="Список обращений">
                <x-filament::section heading="Список обращений" compact>
                    <div class="support-workspace-list">
                        @foreach($workspace['rows'] as $entry)
                            <a class="support-workspace-row {{ $entry->id===$record->id ? 'is-active' : '' }}" href="{{ \App\Filament\Resources\SupportConversations\SupportConversationResource::getUrl('view',['record'=>$entry]) }}" @if($entry->id===$record->id) aria-current="page" @endif>
                                <div class="flex items-center justify-between gap-2"><strong>№{{ $entry->id }} · {{ $entry->owner?->name ?: ($entry->guest_contact['first_name'] ?? $entry->customerType()) }}</strong><time class="text-xs text-gray-500">{{ $entry->last_message_at->format('H:i') }}</time></div>
                                <p class="truncate text-xs text-gray-500">{{ \Illuminate\Support\Str::limit($entry->lastCustomerMessage?->body ?? 'Переписка недоступна',100) }}</p>
                                <div class="flex flex-wrap gap-1"><x-filament::badge :color="$entry->owner_id ? 'success' : 'warning'">{{ $entry->customerType() }}</x-filament::badge><x-filament::badge :color="\App\Filament\Resources\SupportConversations\SupportConversationResource::moderationColor($entry->moderation_state)">{{ \App\Filament\Resources\SupportConversations\SupportConversationResource::moderationLabels()[$entry->moderation_state] ?? 'Неизвестно' }}</x-filament::badge></div>
                            </a>
                        @endforeach
                    </div>
                    <a class="text-sm font-medium underline" href="{{ \App\Filament\Resources\SupportConversations\SupportConversationResource::getUrl('index',['activeTab'=>$workspace['active']]) }}">Все обращения и фильтры</a>
                </x-filament::section>
            </aside>
            <div class="support-workspace-detail space-y-3">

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
            <div class="support-workspace-separator"></div>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="space-y-2">
                    <x-filament::badge :color="match($record->state) {'new'=>'warning','in_progress'=>'success','closed'=>'gray','spam'=>'danger',default=>'gray'}">
                        {{ \App\Filament\Resources\SupportConversations\SupportConversationResource::labels()[$record->state] ?? 'Неизвестно' }}
                    </x-filament::badge>
                    <x-filament::badge :color="\App\Filament\Resources\SupportConversations\SupportConversationResource::moderationColor($record->moderation_state)">{{ \App\Filament\Resources\SupportConversations\SupportConversationResource::moderationLabels()[$record->moderation_state] ?? 'Неизвестно' }}</x-filament::badge>
                    @if($record->review_required || $record->isRestricted())
                        <div class="support-workspace-risk {{ $record->moderation_state==='quarantine' ? 'is-quarantine' : '' }}">
                            @if($record->moderation_state === 'review')
                                <p class="font-semibold text-sm">Требуется ручная проверка. Признаки не доказывают мошенничество.</p>
                                <p class="text-xs">Ожидает с {{ $record->review_started_at?->format('H:i') ?? '—' }} · @if($this->reviewDeadline()?->isPast()) Срок проверки истёк @else Проверить до {{ $this->reviewDeadline()?->format('H:i') ?? '—' }} @endif</p>
                                <p class="text-xs">До решения обычные уведомления и ответы менеджеров приостановлены.</p>
                            @elseif($record->moderation_state === 'quarantine')
                                <p class="font-semibold text-sm">Карантин · решение модератора</p>
                                @unless($record->purged_at)<p class="text-xs">Восстановление возможно до очистки подтверждённого спама. Переписка и история сохраняются до истечения срока.</p>@endunless
                            @else
                                <p class="font-semibold text-sm">Требуется ручная проверка. Признаки не доказывают мошенничество.</p><p class="text-xs">Обращение доступно обычной очереди с предупреждением.</p>
                            @endif
                            @if($reasons=$this->riskReasons())<div class="flex flex-wrap gap-1 mt-2">@foreach($reasons as $reason)<x-filament::badge :color="$record->moderation_state==='quarantine' ? 'danger' : 'warning'">{{ $reason }}</x-filament::badge>@endforeach</div>@endif
                        </div>
                    @endif
                    @can('moderate', $record)
                        @if($observation = $this->behaviorObservation())
                            <div class="text-xs text-gray-600 dark:text-gray-400 space-y-1" data-testid="support-behavior-observation">
                                <p class="font-semibold">Поведенческое наблюдение · не влияет на маршрутизацию</p>
                                <p>{{ $observation['summary'] }}. Не является доказательством спама или мошенничества.</p>
                                @if($observation['reasons'])<p>{{ implode(' · ', $observation['reasons']) }}</p>@endif
                            </div>
                        @endif
                    @endcan
                    @if($record->purged_at)<p class="text-sm text-gray-600 dark:text-gray-400">Подтверждённое спам-содержимое очищено после карантина. Разметку можно исправить, текст восстановить нельзя.</p>@endif
                    @if(in_array($record->state, ['new','in_progress'], true) && !$record->isRestricted() && !$this->canWork())<p class="text-sm text-gray-600 dark:text-gray-400">Обращение обрабатывает другой менеджер или у вас нет права ответа.</p>@endif
                </div>
                <div class="flex flex-wrap gap-2">
                    @if($this->canWork())
                        @if($record->assigned_to !== auth()->id())<x-filament::button wire:click="take" size="sm">Взять в работу</x-filament::button>@endif
                        <x-filament::button wire:click="close" color="gray" size="sm">Закрыть</x-filament::button>
                    @endif
                    @can('moderate', $record)
                        @if($record->moderation_state === 'review')
                            <x-filament::button wire:click="notSpam" size="sm">Передать менеджеру</x-filament::button>
                        @elseif($record->moderation_state === 'quarantine')
                            @if(!$record->purged_at || $record->trainingSample?->spam === true)<x-filament::button wire:click="notSpam" size="sm">{{ $record->purged_at ? 'Исправить метку' : 'Восстановить обращение' }}</x-filament::button>@endif
                        @elseif($record->state !== 'closed' && !$record->purged_at)
                            <x-filament::button wire:click="requestReview" color="gray" size="sm">Передать на проверку</x-filament::button>
                            @if($record->moderation_state === 'warning' || $record->trainingSample?->spam !== false)<x-filament::button wire:click="notSpam" color="gray" size="sm">Не спам</x-filament::button>@endif
                        @endif
                        @if(($record->moderation_state !== 'quarantine' && !$record->purged_at) || ($record->purged_at && $record->trainingSample?->spam !== true))
                            <x-filament::button wire:click="spam" wire:confirm="Поместить обращение в карантин и учесть метку спама?" color="danger" outlined size="sm">В спам / карантин</x-filament::button>
                        @endif
                    @endcan
                    <x-filament::button wire:click="refreshMessages" color="gray" outlined size="sm">Обновить</x-filament::button>
                </div>
            </div>
            @error('state') <p role="alert" class="mt-2 text-sm text-danger-600">{{ $message }}</p> @enderror
        </x-filament::section>
        @can('moderate', $record)
            @if($dataset = $this->datasetSummary())
                <x-filament::section heading="Ручная разметка выборки" compact collapsible collapsed>
                    <p class="text-xs text-gray-500">Не изменяет очередь, назначение менеджера или решение о карантине. Хранится до {{ $dataset['expires_at'] }}.</p>
                    @if($dataset['revision'])<p class="text-xs text-gray-500">Метка версии {{ $dataset['revision'] }} · {{ $dataset['partition'] === 'train' ? 'Обучающая часть' : 'Проверочная часть' }}</p>@endif
                    @if($dataset['time_excluded'])<p class="text-xs text-warning-600">Исключено из сводной выборки: временная граница или политика выборки не подтверждена. Метка и её исходная часть сохраняются.</p>@endif
                    @php($datasetStale = $before || $datasetMessage !== $dataset['message'] || $datasetRevision !== $dataset['revision'])
                    @if($datasetStale)<p role="status" class="text-xs text-warning-600">Переписка или метка изменились. Обновите метки и последние сообщения перед подтверждением.</p>@endif
                    <form wire:submit="saveDataset" class="space-y-2" data-testid="support-dataset-label">
                        @foreach(['datasetPurpose'=>['Назначение', \App\Services\SupportChat\TrainingDataset::PURPOSES], 'datasetSafety'=>['Безопасность', \App\Services\SupportChat\TrainingDataset::SAFETY], 'datasetReason'=>['Основание', \App\Services\SupportChat\TrainingDataset::REASONS]] as $field => [$title, $options])
                            <label for="{{ $field }}" class="block text-sm font-medium">{{ $title }}</label>
                            <x-filament::input.wrapper>
                                <x-filament::input.select id="{{ $field }}" wire:model="{{ $field }}">
                                    <option value="">Выберите</option>
                                    @foreach($options as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        @endforeach
                        @error('dataset')<p role="alert" class="text-sm text-danger-600">{{ $message }}</p>@enderror
                        <div class="flex flex-wrap gap-2"><x-filament::button type="submit" size="sm" :disabled="$datasetStale" wire:loading.attr="disabled">Подтвердить разметку</x-filament::button>
                            <x-filament::button type="button" wire:click="reloadDataset" size="sm" color="gray" outlined>Обновить метки</x-filament::button></div>
                    </form>
                </x-filament::section>
            @endif
        @endcan
        <x-filament::section heading="Переписка">
            @php($threadMessages = $this->messages())
            @if(count($threadMessages) === 50 || $before)
            <div class="flex flex-wrap gap-2 mb-3">
                @if(count($threadMessages) === 50)<x-filament::button wire:click="more" color="gray" outlined size="sm">Предыдущие сообщения</x-filament::button>@endif
                @if($before)<x-filament::button wire:click="latest" color="gray" outlined size="sm">Последние сообщения</x-filament::button>@endif
            </div>
            @endif
            <div class="space-y-2" aria-label="Переписка">
                @forelse($threadMessages as $message)
                    <article wire:key="support-message-{{ $message->id }}" class="max-w-3xl space-y-2 rounded-lg border border-gray-200 p-3 dark:border-white/10 {{ $message->author === 'manager' ? 'ml-auto bg-gray-50 dark:bg-white/5' : 'bg-white dark:bg-gray-900' }}">
                        <div class="flex flex-wrap items-center justify-between gap-2"><p class="font-semibold text-sm">{{ $message->author === 'manager' ? 'Менеджер' : ($message->sender_id !== null ? 'Покупатель' : ($record->owner_id !== null ? 'Гость (до входа)' : $contact['type'])) }}</p><time class="text-xs text-gray-500" datetime="{{ $message->created_at->toIso8601String() }}">{{ $message->created_at->format('d.m.Y H:i') }}</time></div>
                        <p class="whitespace-pre-wrap text-sm" style="overflow-wrap:anywhere">{{ $message->body }}</p>
                        @if($message->risk_reasons)<p class="text-xs text-warning-600 dark:text-warning-400">Сигналы проверки: {{ implode(', ', array_map(fn ($reason) => \App\Models\SupportMessage::reasonLabel($reason), $message->risk_reasons)) }}</p>@endif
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
        <x-filament::section heading="История решений" compact>
            <div class="space-y-2">
                @forelse($this->moderationHistory() as $action)
                    <div class="flex items-start gap-2 border-b border-gray-200 pb-2 dark:border-white/10">
                        <span class="text-gray-400">●</span><div class="flex-1"><p class="font-medium text-sm">{{ ['warning'=>'Предупреждение фильтра','review'=>'Направлено на проверку','review_overdue'=>'Срок проверки истёк','spam'=>'Подтверждён спам','not_spam'=>'Подтверждено обычное обращение / восстановлено','purge'=>'Подтверждённый спам очищен','dataset_label'=>'Ручная разметка выборки'][$action->action] ?? 'Решение модерации' }}</p><p class="text-xs text-gray-500">{{ $action->actor_id ? 'Сотрудник №'.$action->actor_id : 'Система' }} @if($action->label_version) · метка версии {{ $action->label_version }} @endif</p>@if($action->reason_codes)<p class="text-xs text-gray-500">{{ $action->action === 'dataset_label' ? \App\Services\SupportChat\TrainingDataset::auditSummary($action->reason_codes) : implode(', ',array_map(fn($reason)=>\App\Models\SupportMessage::reasonLabel($reason),$action->reason_codes)) }}</p>@endif</div><time class="text-xs text-gray-500">{{ $action->created_at->format('d.m.Y H:i') }}</time>
                    </div>
                @empty
                    <p class="text-sm text-gray-500">Решений модерации пока нет.</p>
                @endforelse
            </div>
        </x-filament::section>
            </div>
        </div>
    </div>
</x-filament-panels::page>
