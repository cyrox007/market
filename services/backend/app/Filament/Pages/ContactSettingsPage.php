<?php

namespace App\Filament\Pages;

use App\Models\Settings\ContactSettings;
use App\Models\Settings\ContactSettingsReconciliationRequired;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use UnitEnum;

class ContactSettingsPage extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPhone;

    protected static ?string $navigationLabel = null;

    protected static ?string $title = null;

    protected static string|UnitEnum|null $navigationGroup = 'Настройки';

    protected static ?int $navigationSort = 10;

    public ?array $data = [];

    #[Locked]
    public string $loadedHash = '';

    private function canEditOrganization(): bool
    {
        return auth()->user()?->hasAnyRole(['super_admin','admin']) ?? false;
    }

    private function snapshot(ContactSettings $settings): string
    {
        return hash('sha256',json_encode($settings->getRawOriginal(),JSON_THROW_ON_ERROR));
    }

    private function formRows(array $rows,string $key): array
    {
        return array_values(array_map(fn($row)=>is_string($row)?[$key=>$row]:(is_array($row)?$row:[]),$rows));
    }

    public function mount(): void
    {
        abort_unless(auth()->user()?->isStaff(),403);
        try { $settings = ContactSettings::getInstance()->refresh(); }
        catch (ContactSettingsReconciliationRequired) {
            abort(409,'Требуется сверка существующих глобальных настроек администратором перед внесением изменений.');
        }
        $this->loadedHash=$this->snapshot($settings);

        $phones = $settings->phones ?? [];
        $emails = $settings->emails ?? [];
        $socialNetworks = $settings->social_networks ?? [];
        $workingHours = $settings->working_hours ?? [];

        if (!is_array($phones)) {
            $phones = [];
        }
        if (!is_array($emails)) {
            $emails = [];
        }
        if (!is_array($socialNetworks)) {
            $socialNetworks = [];
        }
        if (!is_array($workingHours)) {
            $workingHours = [];
        }

        $phones = $this->formRows($phones,'phone');
        $emails = $this->formRows($emails,'email');
        $socialNetworks = array_values($socialNetworks);
        $workingHours = array_values($workingHours);

        $this->form->fill([
            'home_meta_title' => $settings->home_meta_title ?? null,
            'company_name' => $settings->company_name ?? null,
            'address' => $settings->address ?? null,
            'phones' => $phones,
            'emails' => $emails,
            'social_networks' => $socialNetworks,
            'map_embed' => $settings->map_embed ?? null,
            'working_hours' => $workingHours,
            ...($this->canEditOrganization() ? Arr::only($settings->getAttributes(),ContactSettings::ORGANIZATION_FIELDS) : []),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('filament/admin_sv/contact_settings_page.основнаяинформация'))
                    ->schema([
                        TextInput::make('company_name')
                            ->label(__('filament/admin_sv/contact_settings_page.названиекомпании'))
                            ->maxLength(255),
                        Textarea::make('address')
                            ->label(__('filament/admin_sv/contact_settings_page.адрес'))
                            ->rows(3),
                    ])->columns(1),
                Section::make('Организация')
                    ->description('Юридические реквизиты продавца. Не изменяют ранее опубликованные редакции документов.')
                    ->visible(fn()=> $this->canEditOrganization())
                    ->schema([
                        TextInput::make('organization_full_name')->label('Полное наименование')->maxLength(255),
                        TextInput::make('organization_short_name')->label('Краткое наименование')->maxLength(255),
                        TextInput::make('organization_inn')->label('ИНН организации')->maxLength(10)->rule('regex:/^\d{10}$/D'),
                        TextInput::make('organization_kpp')->label('КПП')->maxLength(9)->rule('regex:/^\d{4}[0-9A-Z]{2}\d{3}$/D'),
                        TextInput::make('organization_ogrn')->label('ОГРН')->maxLength(13)->rule('regex:/^\d{13}$/D'),
                        TextInput::make('organization_okpo')->label('ОКПО')->maxLength(8)->rule('regex:/^\d{8}$/D'),
                        Textarea::make('organization_legal_address')->label('Юридический адрес')->maxLength(500)->rows(2),
                        Textarea::make('organization_factual_address')->label('Фактический адрес')->maxLength(500)->rows(2),
                        Textarea::make('organization_postal_address')->label('Почтовый адрес')->maxLength(500)->rows(2),
                        TextInput::make('organization_director')->label('Руководитель')->maxLength(255),
                    ])->columns(2),
                Section::make('Банковские реквизиты')
                    ->description('Сведения организации, не параметры подключения эквайринга. Не публикуются новым API.')
                    ->visible(fn()=> $this->canEditOrganization())
                    ->schema([
                        TextInput::make('organization_bank_name')->label('Наименование банка')->maxLength(255),
                        TextInput::make('organization_bank_bik')->label('БИК')->maxLength(9)->rule('regex:/^\d{9}$/D'),
                        TextInput::make('organization_bank_account')->label('Расчётный счёт')->maxLength(20)->rule('regex:/^\d{20}$/D'),
                        TextInput::make('organization_bank_correspondent_account')->label('Корреспондентский счёт')->maxLength(20)->rule('regex:/^\d{20}$/D'),
                    ])->columns(2),
                Section::make('SEO главной страницы')
                    ->schema([
                        TextInput::make('home_meta_title')
                            ->label('Meta Title')
                            ->maxLength(255)
                            ->helperText('Заголовок вкладки браузера и HTML-тег title главной страницы.'),
                    ]),
                Section::make(__('filament/admin_sv/contact_settings_page.контакты'))
                    ->schema([
                        Repeater::make('phones')
                            ->label(__('filament/admin_sv/contact_settings_page.телефоны'))
                            ->schema([
                                TextInput::make('phone')
                                    ->label(__('filament/admin_sv/contact_settings_page.телефон'))
                                    ->maxLength(255),
                                ...$this->contactMetadataFields(),
                            ])->columns(2)
                            ->reorderable(false)
                            ->defaultItems(0)
                            ->itemLabel(fn(array $state): ?string => $state['phone'] ?? null),
                        Repeater::make('emails')
                            ->label(__('filament/admin_sv/contact_settings_page.emailадреса'))
                            ->schema([
                                TextInput::make('email')
                                    ->label(__('filament/admin_sv/contact_settings_page.email'))
                                    ->email()
                                    ->maxLength(255),
                                ...$this->contactMetadataFields(),
                            ])->columns(2)
                            ->reorderable(false)
                            ->defaultItems(0)
                            ->itemLabel(fn(array $state): ?string => $state['email'] ?? null),
                    ]),
                Section::make(__('filament/admin_sv/contact_settings_page.социальныесети'))
                    ->schema([
                        Repeater::make('social_networks')
                            ->label(__('filament/admin_sv/contact_settings_page.социальныесети'))
                            ->schema([
                                TextInput::make('name')
                                    ->label(__('filament/admin_sv/contact_settings_page.название'))
                                    ->maxLength(255),
                                TextInput::make('url')
                                    ->label(__('filament/admin_sv/contact_settings_page.u_r_l'))
                                    ->url()
                                    ->maxLength(255),
                            ])
                            ->reorderable(false)
                            ->defaultItems(0)
                            ->itemLabel(fn(array $state): ?string => $state['name'] ?? null),
                    ]),
                Section::make(__('filament/admin_sv/contact_settings_page.картаирабочиечасы'))
                    ->schema([
                        Textarea::make('map_embed')
                            ->label(__('filament/admin_sv/contact_settings_page.кодвстраиваниякарты'))
                            ->rows(5)
                            ->helperText('HTML код для встраивания карты (iframe)'),
                        Repeater::make('working_hours')
                            ->label(__('filament/admin_sv/contact_settings_page.рабочиечасы'))
                            ->reorderable(false)
                            ->schema([
                                TextInput::make('day')
                                    ->label(__('filament/admin_sv/contact_settings_page.деньнедели'))
                                    ->maxLength(255),
                                TextInput::make('hours')
                                    ->label(__('filament/admin_sv/contact_settings_page.часыработы'))
                                    ->maxLength(255)
                                    ->placeholder('9:00 - 18:00'),
                            ])
                            ->defaultItems(0)
                            ->itemLabel(fn(array $state): ?string => ($state['day'] ?? '') . ' - ' . ($state['hours'] ?? '')),
                    ]),
            ])
            ->statePath('data');
    }

    private function contactMetadataFields(): array
    {
        return [
            TextInput::make('label')->label('Подпись')->maxLength(100)->visible(fn()=> $this->canEditOrganization()),
            Select::make('purpose')->label('Назначение')->options(ContactSettings::CONTACT_PURPOSES)->visible(fn()=> $this->canEditOrganization()),
            Toggle::make('is_primary')->label('Основной контакт')->visible(fn()=> $this->canEditOrganization()),
        ];
    }

    public function save(): void
    {
        abort_unless(auth()->user()?->isStaff(),403);
        try {
            $data=$this->form->getState();
            DB::transaction(function () use ($data): void {
                $settings=ContactSettings::query()->lockForUpdate()->find(1);
                if (!$settings) { throw ValidationException::withMessages(['data'=>'Настройки изменились. Обновите страницу.']); }
                $actor=auth()->user()?->fresh();
                abort_unless($actor?->isStaff(),403);
                if (! hash_equals($this->loadedHash,$this->snapshot($settings))) {
                    throw ValidationException::withMessages(['data'=>'Настройки изменились. Обновите страницу.']);
                }
                $admin=$actor->hasAnyRole(['super_admin','admin']);
                $allowed=['company_name','home_meta_title','address','phones','emails','social_networks','map_embed','working_hours'];
                if ($admin) { $allowed=[...$allowed,...ContactSettings::ORGANIZATION_FIELDS]; }
                $data=Arr::only($data,$allowed);
                if ($admin) { $this->validateOrganization($data); }
                $data=$this->normalizeRepeaterData($data,$settings,$admin);
                $settings->update($data);
            });

            \Filament\Notifications\Notification::make()
                ->title(__('filament/admin_sv/contact_settings_page.настройкисохранены'))->success()->send();
            $this->mount();
        } catch (ValidationException $e) { throw $e; }
        catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) { throw $e; }
        catch (\Throwable) {
            \Filament\Notifications\Notification::make()
                ->title(__('filament/admin_sv/contact_settings_page.ошибкасохранения'))->danger()->send();
        }
    }

    private function validateOrganization(array $data): void
    {
        $inn=$data['organization_inn']??null;
        if (is_string($inn)&&$inn!=='') {
            $weights=[2,4,10,3,5,9,4,6,8]; $sum=0;
            foreach ($weights as $i=>$weight) { $sum+=(int)($inn[$i]??0)*$weight; }
            if (!preg_match('/^\d{10}$/D',$inn)||$sum%11%10!==(int)substr($inn,-1)) {
                throw ValidationException::withMessages(['data.organization_inn'=>'Проверьте контрольную цифру ИНН.']);
            }
        }
        $ogrn=$data['organization_ogrn']??null;
        if (is_string($ogrn)&&$ogrn!==''&&(!preg_match('/^\d{13}$/D',$ogrn)||((int)substr($ogrn,0,12))%11%10!==(int)substr($ogrn,-1))) {
            throw ValidationException::withMessages(['data.organization_ogrn'=>'Проверьте контрольную цифру ОГРН.']);
        }
    }

    private function normalizeRepeaterData(array $data,ContactSettings $settings,bool $admin): array
    {
        foreach (['phones'=>'phone','emails'=>'email'] as $field=>$key) {
            if (! array_key_exists($field,$data)) { continue; }
            $old=$settings->{$field}??[];
            $rows=[]; $countPrimary=0;
            foreach (array_values($data[$field]??[]) as $index=>$item) {
                if (! is_array($item)) { continue; }
                $raw=$item[$key]??null;
                $value=is_string($raw)?trim($raw):'';
                if ($value==='') {
                    if ($admin && (filled($item['label']??null)||filled($item['purpose']??null)||($item['is_primary']??false))) {
                        throw ValidationException::withMessages(["data.$field"=>'Укажите контакт для его назначения.']);
                    }
                    continue;
                }
                // Match unchanged legacy entries by value; preserve extra stored metadata without taking arbitrary form keys.
                $previous=null;
                foreach ($old as $i=>$row) {
                    $oldValue=is_array($row)?($row[$key]??null):$row;
                    if (is_string($oldValue)&&trim($oldValue)===$value) { $previous=$row; unset($old[$i]); break; }
                }
                if (! ContactSettings::validContact($key,$value) && $previous===null) {
                    throw ValidationException::withMessages(["data.$field"=>'Укажите корректный контакт.']);
                }
                $next=is_array($previous)?$previous:[$key=>$value];
                $next[$key]=$value;
                if ($admin) {
                    $label=trim((string)($item['label']??'')); $purpose=$item['purpose']??null; $primary=filter_var($item['is_primary']??false,FILTER_VALIDATE_BOOLEAN);
                    if ($purpose!==null && $purpose!=='' && ! isset(ContactSettings::CONTACT_PURPOSES[$purpose])) {
                        throw ValidationException::withMessages(["data.$field"=>'Выберите допустимое назначение.']);
                    }
                    foreach (['label'=>$label,'purpose'=>$purpose,'is_primary'=>$primary] as $meta=>$metaValue) {
                        if ($metaValue===null||$metaValue===''||$metaValue===false) { unset($next[$meta]); }
                        else { $next[$meta]=$metaValue; }
                    }
                }
                if (($next['is_primary']??false)===true && ++$countPrimary>1) {
                    throw ValidationException::withMessages(["data.$field"=>'Можно выбрать только один основной контакт.']);
                }
                if (($next['is_primary']??false)===true && ! ContactSettings::validContact($key,$value)) {
                    throw ValidationException::withMessages(["data.$field"=>'Основной контакт должен быть корректным.']);
                }
                $rows[]=is_string($previous)&&count($next)===1?$previous:$next;
            }
            $data[$field]=$rows===[]&&$settings->{$field}===null?null:$rows;
        }
        foreach (['social_networks','working_hours'] as $field) {
            if (! array_key_exists($field,$data)) { continue; }
            $rows=array_values(array_filter($data[$field]??[],fn($item)=>is_array($item)&&!empty(array_filter($item,fn($value)=>$value!==null&&$value!==''))));
            $data[$field]=$rows===[]&&$settings->{$field}===null?null:$rows;
        }
        return $data;
    }

    protected function getFormActions(): array
    {
        return [
            Action::make('save')
                ->label(__('filament/admin_sv/contact_settings_page.save'))
                ->submit('save'),
        ];
    }

    public function getCachedFormActions(): array
    {
        return $this->getFormActions();
    }

    public function getView(): string
    {
        return 'filament.pages.contact-settings-page';
    }
    public function getTitle(): string
    {
        return __('filament/admin_sv/contact_settings_page.title');
    }
    public static function getNavigationLabel(): string
    {
        return __('filament/admin_sv/contact_settings_page.navigation_label');
    }


}
