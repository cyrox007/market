<?php

namespace App\Filament\Pages;

use App\Filament\Resources\Orders\RelationManagers\FiscalReceiptsRelationManager;
use App\Models\Payment\FiscalReceipt;
use App\Services\Fiscalization\ConnectionSettings;
use App\Services\Fiscalization\Ferma;
use App\Services\Fiscalization\FermaValidationRejection;
use App\Services\Fiscalization\Fiscalization;
use App\Services\Fiscalization\ReceiptPayload;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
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

    public string $lookupRnm = '';

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasRole('super_admin');
    }

    public function checkHealth(Ferma $ferma): void
    {
        abort_unless(static::canAccess(), 403);
        $settings = app(ConnectionSettings::class)->all();
        if (! $settings['device_id'] || ! $settings['login'] || ! $settings['password']) {
            $this->health = 'Для диагностики укажите учётные данные и идентификатор ККТ.';
            return;
        }

        try {
            $rnm = trim($this->lookupRnm);
            if ($rnm !== '' && ! preg_match('/^\d{16}$/D', $rnm)) {
                $this->health = 'Укажите 16 цифр РНМ.';
                return;
            }
            $data = $ferma->health($rnm === '' ? null : $rnm);
            $device = collect($data['Data'] ?? [])->first(fn (array $row) => $rnm === ''
                ? (string) ($row['deviceId'] ?? '') === (string) $settings['device_id']
                : (string) ($row['rnm'] ?? '') === $rnm);
            $this->health = $device
                ? sprintf('ID ККТ %s · РНМ %s · %s', $device['deviceId'], $device['rnm'] ?? 'не указан', $device['kktState'] ?? 'статус не указан')
                : 'ККТ с этим идентификатором не найдена.';
        } catch (RuntimeException $failure) {
            $this->health = match ($failure->getMessage()) {
                'ferma_health_temporarily_unavailable' => 'Ferma временно не отвечает на запрос состояния.',
                'ferma_health_auth_rejected' => 'Ferma отклонила авторизацию API.',
                default => 'Запрос состояния Ferma завершился ошибкой.',
            };
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('settings')->label('Настройки подключения')
                ->fillForm(fn () => $this->publicSettings())
                ->schema([
                    Select::make('mode')->label('Режим после разрешения выпуска')
                        ->options(['off' => 'Отключён', 'ferma' => 'Ferma', 'sberbank' => 'Сбербанк'])->required(),
                    TextInput::make('cutover_at')->label('Дата переключения (ISO 8601)')
                        ->placeholder('2026-12-24T12:00:00+03:00'),
                    TextInput::make('inn')->label('ИНН')->required(),
                    TextInput::make('device_id')->label('Идентификатор ККТ')->integer()->minValue(1),
                    Select::make('taxation')->label('СНО')->options(array_combine(ConnectionSettings::TAX_SYSTEMS, ConnectionSettings::TAX_SYSTEMS)),
                    Select::make('goods_vat')->label('НДС товаров')->options(array_combine(ConnectionSettings::VAT, ConnectionSettings::VAT)),
                    Select::make('services_vat')->label('НДС услуг')->options(array_combine(ConnectionSettings::VAT, ConnectionSettings::VAT)),
                    TextInput::make('settlement_address')->label('Место расчёта')->maxLength(255),
                    TextInput::make('login')->label('Новый логин')->maxLength(255)->autocomplete('off'),
                    TextInput::make('password')->label('Новый пароль')->password()->maxLength(255)->autocomplete('new-password'),
                ])
                ->action(function (array $data): void {
                    abort_unless(static::canAccess(), 403);
                    app(ConnectionSettings::class)->save($data, (int) auth()->id());
                    $this->health = null;
                    Notification::make()->title('Настройки кассы сохранены')->success()->send();
                }),
        ];
    }

    public function publicSettings(): array
    {
        return array_intersect_key(app(ConnectionSettings::class)->all(), array_flip(ConnectionSettings::PUBLIC_FIELDS));
    }

    public function table(Table $table): Table
    {
        return $table->query(FiscalReceipt::query())
            ->columns([TextColumn::make('order_id')->label('ID заказа')->searchable(),
                ...FiscalReceiptsRelationManager::receiptColumns(),
                TextColumn::make('supersedes_id')->label('ID исходной попытки')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('prepared_by')->label('ID оператора')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('state')->label('Состояние')->options([
                    'review' => 'Требуется проверка', 'queued' => 'В очереди',
                    'checking' => 'Ожидается подтверждение', 'issued' => 'Сформирован',
                    'external' => 'В зоне ответственности банка',
                    'superseded' => 'Есть новая попытка',
                ]),
            ])
            ->recordActions([
                Action::make('history')->label('Журнал')
                    ->modalHeading('Журнал операции')->modalSubmitAction(false)
                    ->modalContent(fn (FiscalReceipt $record) => view('filament.pages.fiscal-history', [
                        'events' => DB::table('fiscal_receipt_events')->where('fiscal_receipt_id', $record->id)->orderByDesc('id')->get(),
                    ])),
                Action::make('allocate')->label('Распределить по позициям')
                    ->visible(fn (FiscalReceipt $record) => $record->kind !== 'settlement' && $this->canPrepare($record))
                    ->modalDescription(fn (FiscalReceipt $record) => 'Распределите '.number_format($record->amount_minor / 100, 2, ',', ' ').' ₽ по сохранённым позициям.')
                    ->fillForm(fn (FiscalReceipt $record) => ['lines' => app(Fiscalization::class)->allocationFields($record)])
                    ->schema([
                        Repeater::make('lines')->label('Позиции')->addable(false)->deletable(false)->reorderable(false)
                            ->schema([
                                Hidden::make('position'),
                                TextInput::make('label')->label('Позиция')->disabled()->dehydrated(false),
                                TextInput::make('amount')->label('Сумма в рублях')->regex('/^\d{1,9}(?:[.,]\d{1,2})?$/D'),
                            ])->columns(2),
                    ])
                    ->action(function (FiscalReceipt $record, array $data): void {
                        abort_unless(static::canAccess(), 403);
                        $allocation = [];
                        foreach ($data['lines'] as $line) {
                            if (filled($line['amount'])) {
                                $key = $line['position'];
                                abort_if(array_key_exists($key, $allocation), 422);
                                $allocation[$key] = ReceiptPayload::minor(str_replace(',', '.', $line['amount']));
                            }
                        }
                        $this->enqueue(fn () => app(Fiscalization::class)->prepare($record, array_filter($allocation), (int) auth()->id()));
                    }),
                Action::make('prepare_settlement')->label('Подготовить окончательный расчёт')->requiresConfirmation()
                    ->visible(fn (FiscalReceipt $record) => $record->kind === 'settlement' && $this->canPrepare($record))
                    ->action(function (FiscalReceipt $record): void {
                        abort_unless(static::canAccess(), 403);
                        $this->enqueue(fn () => app(Fiscalization::class)->prepare($record, [], (int) auth()->id()));
                    }),
                Action::make('recover_rejected')->label('Перевыпустить после отказа Ferma')->requiresConfirmation()
                    ->modalDescription('Сначала исправьте реквизиты кассы или заказа. Система сверит отказ по исходному номеру операции.')
                    ->visible(fn (FiscalReceipt $record) => $record->state === 'review' && $record->provider === 'ferma'
                        && in_array($record->reason, ['ferma_kkt_error', FermaValidationRejection::REASON], true))
                    ->action(function (FiscalReceipt $record): void {
                        abort_unless(static::canAccess(), 403);
                        $this->enqueue(fn () => app(Fiscalization::class)->recoverRejected($record, (int) auth()->id()));
                    }),
                Action::make('recheck')->label('Проверить в Ferma')->requiresConfirmation()
                    ->visible(fn (FiscalReceipt $record) => $record->state === 'review'
                        && $record->provider === 'ferma' && $record->checks > 0
                        && $record->reason !== FermaValidationRejection::REASON)
                    ->action(function (FiscalReceipt $record): void {
                        abort_unless(static::canAccess(), 403);
                        DB::transaction(function () use ($record): void {
                            $receipt = FiscalReceipt::query()->lockForUpdate()->findOrFail($record->id);
                            if ($receipt->state === 'review' && $receipt->provider === 'ferma' && $receipt->checks > 0
                                && $receipt->reason !== FermaValidationRejection::REASON) {
                                $receipt->update(['state' => 'checking', 'next_check_at' => now(), 'reason' => null]);
                            }
                        });
                    }),
            ]);
    }

    private function enqueue(callable $operation): void
    {
        try {
            $operation();
        } catch (ValidationException $failure) {
            Notification::make()->title($failure->getMessage())->danger()->send();
            return;
        }

        Notification::make()->title('Кассовая операция поставлена в очередь')->success()->send();
    }

    private function canPrepare(FiscalReceipt $record): bool
    {
        return $record->state === 'review' && $record->provider === 'ferma' && $record->checks === 0;
    }

    public function effectiveMode(): string
    {
        return match (Fiscalization::mode()) {
            'ferma' => 'Ferma', 'sberbank' => 'Сбербанк', default => 'Отключён',
        };
    }
}
