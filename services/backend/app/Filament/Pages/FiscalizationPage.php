<?php

namespace App\Filament\Pages;

use App\Filament\Resources\Orders\RelationManagers\FiscalReceiptsRelationManager;
use App\Models\Payment\FiscalReceipt;
use App\Services\Fiscalization\Ferma;
use App\Services\Fiscalization\Fiscalization;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use RuntimeException;
use UnitEnum;

class FiscalizationPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-receipt-percent';
    protected static ?string $title = 'Онлайн-касса';
    protected static string|UnitEnum|null $navigationGroup = 'Интеграции';
    protected string $view = 'filament.pages.fiscalization';

    #[Locked]
    public ?string $health = null;

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasRole('super_admin');
    }

    public function checkHealth(Ferma $ferma): void
    {
        abort_unless(static::canAccess(), 403);
        if (! config('fiscalization.device_id') || ! config('fiscalization.login') || ! config('fiscalization.password')) {
            $this->health = 'Для диагностики укажите учётные данные и идентификатор ККТ.';
            return;
        }

        try {
            $data = $ferma->health();
            $this->health = data_get($data, 'Data.0.kktState') ?: 'ККТ с этим идентификатором не найдена.';
        } catch (RuntimeException) {
            $this->health = 'Запрос состояния Ferma завершился ошибкой.';
        }
    }

    public function table(Table $table): Table
    {
        return $table->query(FiscalReceipt::query())
            ->columns([TextColumn::make('order_id')->label('ID заказа')->searchable(),
                ...FiscalReceiptsRelationManager::receiptColumns()])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('state')->label('Состояние')->options([
                    'review' => 'Требуется проверка', 'queued' => 'В очереди',
                    'checking' => 'Ожидается подтверждение', 'issued' => 'Сформирован',
                    'external' => 'В зоне ответственности банка',
                ]),
            ])
            ->recordActions([
                Action::make('history')->label('Журнал')
                    ->modalHeading('Журнал операции')->modalSubmitAction(false)
                    ->modalContent(fn (FiscalReceipt $record) => view('filament.pages.fiscal-history', [
                        'events' => DB::table('fiscal_receipt_events')->where('fiscal_receipt_id', $record->id)->orderByDesc('id')->get(),
                    ])),
                Action::make('recheck')->label('Проверить в Ferma')->requiresConfirmation()
                    ->visible(fn (FiscalReceipt $record) => $record->state === 'review'
                        && $record->provider === 'ferma' && $record->checks > 0)
                    ->action(function (FiscalReceipt $record): void {
                        abort_unless(static::canAccess(), 403);
                        DB::transaction(function () use ($record): void {
                            $receipt = FiscalReceipt::query()->lockForUpdate()->findOrFail($record->id);
                            if ($receipt->state === 'review' && $receipt->provider === 'ferma' && $receipt->checks > 0) {
                                $receipt->update(['state' => 'checking', 'next_check_at' => now(), 'reason' => null]);
                            }
                        });
                    }),
            ]);
    }

    public function effectiveMode(): string
    {
        return match (Fiscalization::mode()) {
            'ferma' => 'Ferma', 'sberbank' => 'Сбербанк', default => 'Отключён',
        };
    }
}
