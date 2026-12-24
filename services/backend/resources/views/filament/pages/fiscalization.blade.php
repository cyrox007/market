<x-filament-panels::page>
    <x-filament::section heading="Настройки подключения">
        <dl class="grid gap-2">
            <div><dt class="font-medium">Организация</dt><dd>ООО «Мебельный Рай» · ИНН {{ config('fiscalization.inn') }}</dd></div>
            <div><dt class="font-medium">Полка касс</dt><dd>25486</dd></div>
            <div><dt class="font-medium">Способ фискализации</dt><dd>{{ $this->effectiveMode() }}</dd></div>
            <div><dt class="font-medium">Дата переключения</dt><dd>{{ config('fiscalization.cutover_at') ?: 'Не задана' }}</dd></div>
            <div><dt class="font-medium">Идентификатор ККТ Ferma</dt><dd>{{ config('fiscalization.device_id') ?: 'Не задан' }}</dd></div>
            <div><dt class="font-medium">СНО и НДС</dt><dd>{{ implode(' / ', array_filter([config('fiscalization.taxation'), config('fiscalization.goods_vat'), config('fiscalization.services_vat')])) ?: 'Не заданы' }}</dd></div>
        </dl>
    </x-filament::section>
    <x-filament::section heading="Состояние кассы">
        <x-filament::button wire:click="checkHealth">Проверить кассу</x-filament::button>
        @if ($health)
            <p class="mt-3" role="status">{{ $health }}</p>
        @endif
    </x-filament::section>
    <x-filament::section heading="Реестр фискальных чеков">
        {{ $this->table }}
    </x-filament::section>
</x-filament-panels::page>
