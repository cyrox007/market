<?php

namespace App\Filament\Resources\SupportConversations;

use App\Models\SupportConversation;
use App\Policies\SupportConversationPolicy;
use Filament\Resources\Resource;
use Filament\Tables\Table;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\Filter;
use Filament\Actions\ViewAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

final class SupportConversationResource extends Resource
{
    protected static ?string $model = SupportConversation::class;
    protected static ?string $policy = SupportConversationPolicy::class;
    protected static ?string $navigationLabel = 'Обращения покупателей';
    protected static ?string $pluralModelLabel = 'Обращения покупателей';
    protected static ?string $modelLabel = 'Обращение';
    protected static string|\UnitEnum|null $navigationGroup = 'Заказы';
    protected static string|\BackedEnum|null $navigationIcon = \Filament\Support\Icons\Heroicon::OutlinedChatBubbleLeftRight;
    public static function canCreate(): bool { return false; }
    public static function canDelete(Model $record): bool { return false; }
    public static function canDeleteAny(): bool { return false; }
    public static function getEloquentQuery(): Builder
    {
        abort_unless(auth()->user() && Gate::allows('viewAny',SupportConversation::class) && auth()->user()->can('view support_conversations'),403);
        return parent::getEloquentQuery()->visibleToStaff(auth()->user());
    }
    public static function queueTabs(): array
    {
        $tabs=['inbox'=>'Входящие'];
        if (auth()->user()?->can('moderate support_conversations')) { $tabs+=['review'=>'На проверке','quarantine'=>'Карантин']; }
        return $tabs+['closed'=>'Закрытые'];
    }
    public static function queueCounts(): array
    {
        $counts=[]; foreach(self::queueTabs() as $key=>$label) { $counts[$key]=self::getEloquentQuery()->queue($key)->count(); }
        return $counts;
    }
    public static function moderationLabels(): array { return ['normal'=>'Обычное','warning'=>'С предупреждением','review'=>'На проверке','quarantine'=>'Карантин']; }
    public static function moderationColor(string $state): string { return match($state) {'warning','review'=>'warning','quarantine'=>'danger',default=>'gray'}; }
    public static function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn (Builder $query)=>$query->with('owner:id,name'))->columns([
            TextColumn::make('id')->label('№')->searchable(),
            TextColumn::make('customer_type')->label('Клиент')->state(fn (SupportConversation $record) => $record->customerType())->badge()->color(fn ($state) => match($state) {'Покупатель'=>'success','Гость'=>'warning',default=>'gray'}),
            TextColumn::make('owner.name')->label('Имя клиента')->state(fn (SupportConversation $record) => $record->owner?->name ?: ($record->guest_contact['first_name'] ?? null))->placeholder('—')->searchable(),
            TextColumn::make('state')->label('Состояние')->badge()->formatStateUsing(fn ($state) => self::labels()[$state] ?? 'Неизвестно'),
            TextColumn::make('last_customer_id')->label('Новые сообщения')->formatStateUsing(fn ($state, $record) => $state > $record->manager_read_id ? 'Есть' : 'Нет'),
            TextColumn::make('moderation_state')->label('Проверка')->badge()->formatStateUsing(fn ($state) => self::moderationLabels()[$state] ?? 'Неизвестно')->color(fn ($state) => self::moderationColor($state)),
            TextColumn::make('review_started_at')->label('Ожидает с')->dateTime()->placeholder('—'),
            TextColumn::make('last_message_at')->label('Последнее сообщение')->dateTime(),
        ])->filters([SelectFilter::make('state')->label('Состояние')->options(array_diff_key(self::labels(),['spam'=>true])),
            SelectFilter::make('moderation_state')->label('Модерация')->options(self::moderationLabels()),
            SelectFilter::make('risk_reason')->label('Основание риска')->options(array_combine(
                ['frequent_messages','repeated_messages','many_links','unsolicited_promotion','fraud_warning','learned_risk','classifier_unavailable'],
                array_map(fn ($reason)=>\App\Models\SupportMessage::reasonLabel($reason),['frequent_messages','repeated_messages','many_links','unsolicited_promotion','fraud_warning','learned_risk','classifier_unavailable'])
            ))->query(fn ($query,array $data) => filled($data['value'] ?? null) ? $query->whereHas('messages',fn($messages)=>$messages->whereJsonContains('risk_reasons',$data['value'])) : $query),
            SelectFilter::make('customer_type')->label('Тип клиента')->options(['guest'=>'Гость','customer'=>'Покупатель','unknown'=>'Не идентифицирован'])
                ->query(fn ($query, array $data) => match($data['value'] ?? null) {
                    'guest'=>$query->whereNull('owner_id')->whereNotNull('guest_digest'),
                    'customer'=>$query->whereNotNull('owner_id'),
                    'unknown'=>$query->whereNull('owner_id')->whereNull('guest_digest'),
                    default=>$query,
                }),

            Filter::make('unread')->label('Непрочитанные')->query(fn ($query) => $query->whereColumn('last_customer_id', '>', 'manager_read_id')),
            Filter::make('review_required')->label('Требует внимания')->query(fn ($query) => $query->where('review_required', true))])
            ->defaultSort('last_message_at', 'desc')->recordActions([ViewAction::make()]);
    }
    public static function labels(): array { return ['new' => 'Новое', 'in_progress' => 'В работе', 'closed' => 'Закрыто', 'spam' => 'Спам / карантин']; }
    public static function getPages(): array { return ['index' => Pages\ListConversations::route('/'), 'view' => Pages\ViewConversation::route('/{record}')]; }
}
