<x-filament-panels::page>
    @php($settings = $this->publicSettings())
    <x-filament::section heading="Настройки подключения">
        <dl class="grid gap-2">
            <div><dt class="font-medium">Организация</dt><dd>ООО «Мебельный Рай» · ИНН {{ $settings['inn'] }}</dd></div>
            <div><dt class="font-medium">Полка касс</dt><dd>25486</dd></div>
            <div><dt class="font-medium">Способ фискализации</dt><dd>{{ $this->effectiveMode() }}</dd></div>
            <div><dt class="font-medium">Настроенный режим</dt><dd>{{ ['off' => 'Отключён', 'ferma' => 'Ferma', 'sberbank' => 'Сбербанк'][$settings['mode']] ?? 'Отключён' }}</dd></div>
            <div><dt class="font-medium">Дата переключения</dt><dd>{{ $settings['cutover_at'] ?: 'Не задана' }}</dd></div>
            <div><dt class="font-medium">Идентификатор ККТ Ferma</dt><dd>{{ $settings['device_id'] ?: 'Не задан' }}</dd></div>
            <div><dt class="font-medium">СНО и НДС</dt><dd>{{ implode(' / ', array_filter([$settings['taxation'], $settings['goods_vat'], $settings['services_vat']])) ?: 'Не заданы' }}</dd></div>
        </dl>
    </x-filament::section>
    <x-filament::section heading="Состояние кассы">
        <label for="lookup-rnm">РНМ для проверки (необязательно)</label>
        <x-filament::input.wrapper>
            <x-filament::input id="lookup-rnm" wire:model="lookupRnm" type="text" inputmode="numeric" />
        </x-filament::input.wrapper>
        <x-filament::button wire:click="checkHealth">Проверить кассу</x-filament::button>
        @if ($health)
            <p class="mt-3" role="status">{{ $health }}</p>
        @endif
    </x-filament::section>
    <x-filament::section heading="Реестр фискальных чеков">
        {{ $this->table }}
    </x-filament::section>
</x-filament-panels::page>
