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

final class SupportConversationResource extends Resource
{
    protected static ?string $model = SupportConversation::class;
    protected static ?string $policy = SupportConversationPolicy::class;
    protected static ?string $navigationLabel = 'Обращения покупателей';
    protected static ?string $pluralModelLabel = 'Обращения покупателей';
    protected static ?string $modelLabel = 'Обращение';
    protected static string|\UnitEnum|null $navigationGroup = 'Заказы';
    public static function canCreate(): bool { return false; }
    public static function canDelete(Model $record): bool { return false; }
    public static function canDeleteAny(): bool { return false; }
    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('id')->label('№'),
            TextColumn::make('customer_type')->label('Клиент')->state(fn (SupportConversation $record) => $record->customerType())->badge()->color(fn ($state) => match($state) {'Покупатель'=>'success','Гость'=>'warning',default=>'gray'}),
            TextColumn::make('owner_id')->label('Аккаунт')->placeholder('—'),
            TextColumn::make('state')->label('Состояние')->badge()->formatStateUsing(fn ($state) => self::labels()[$state] ?? 'Неизвестно'),
            TextColumn::make('last_customer_id')->label('Новые сообщения')->formatStateUsing(fn ($state, $record) => $state > $record->manager_read_id ? 'Есть' : 'Нет'),
            TextColumn::make('review_required')->label('Проверка')->formatStateUsing(fn ($state) => $state ? 'На проверке' : '—')->badge()->color(fn ($state) => $state ? 'warning' : 'gray'),
            TextColumn::make('last_message_at')->label('Последнее сообщение')->dateTime(),
        ])->filters([SelectFilter::make('state')->label('Состояние')->options(self::labels()),
            SelectFilter::make('customer_type')->label('Тип клиента')->options(['guest'=>'Гость','customer'=>'Покупатель','unknown'=>'Не идентифицирован'])
                ->query(fn ($query, array $data) => match($data['value'] ?? null) {
                    'guest'=>$query->whereNull('owner_id')->whereNotNull('guest_digest'),
                    'customer'=>$query->whereNotNull('owner_id'),
                    'unknown'=>$query->whereNull('owner_id')->whereNull('guest_digest'),
                    default=>$query,
                }),

            Filter::make('unread')->label('Непрочитанные')->query(fn ($query) => $query->whereColumn('last_customer_id', '>', 'manager_read_id')),
            Filter::make('review_required')->label('На проверке')->query(fn ($query) => $query->where('review_required', true))])
            ->defaultSort('last_message_at', 'desc')->recordActions([ViewAction::make()]);
    }
    public static function labels(): array { return ['new' => 'Новое', 'in_progress' => 'В работе', 'closed' => 'Закрыто', 'spam' => 'Спам / карантин']; }
    public static function getPages(): array { return ['index' => Pages\ListConversations::route('/'), 'view' => Pages\ViewConversation::route('/{record}')]; }
}
