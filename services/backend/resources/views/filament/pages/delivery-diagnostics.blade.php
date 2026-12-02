<x-filament-panels::page>
    <x-filament::section heading="Проверка условий" description="Проверка без создания заказа и резерва. Укажите ID товара или ТП и идентификатор региона, города или здания из адресного справочника.">
        <form wire:submit="calculate" class="space-y-4">
            <label class="block">ID товара / ТП
                <x-filament::input.wrapper><x-filament::input type="number" min="1" wire:model="productId" /></x-filament::input.wrapper>
                @error('productId') <span class="text-danger-600">{{ $message }}</span> @enderror
            </label>
            <label class="block">Идентификатор ГАР / адресного справочника
                <x-filament::input.wrapper><x-filament::input type="text" wire:model="destinationId" /></x-filament::input.wrapper>
                @error('destinationId') <span class="text-danger-600">{{ $message }}</span> @enderror
            </label>
            <label class="block">Количество
                <x-filament::input.wrapper><x-filament::input type="number" min="1" max="100" wire:model="quantity" /></x-filament::input.wrapper>
                @error('quantity') <span class="text-danger-600">{{ $message }}</span> @enderror
            </label>
            <x-filament::button type="submit" wire:loading.attr="disabled">Рассчитать</x-filament::button>
            <span wire:loading wire:target="calculate">Выполняется расчёт…</span>
        </form>
    </x-filament::section>
    @if($result)
        <x-filament::section heading="Результат">
            <div class="space-y-3">
                <p>Совпавшие зоны: {{ implode(' → ', $result['zones']) ?: 'Нет общих зон' }}</p>
                <p>Приоритеты: {{ implode(' → ', $result['priorities']) ?: 'Прежняя политика выбора' }}</p>
                <p>Выбранный источник: {{ $result['selected'] ?? 'Не найден' }}</p>
                @if($result['reason']) <p>{{ $result['reason'] }}</p> @endif
                @foreach($result['options'] as $option)
                    <div class="rounded-lg border p-3 dark:border-gray-700">
                        <p class="font-semibold">{{ $option['warehouse'] }} — {{ $option['direction'] }}</p>
                        <p>Стоимость: {{ $option['price'] === null ? 'Уточняется' : number_format($option['price'], 2, ',', ' ') . ' ₽' }}</p>
                        <p>Срок: {{ $option['min'] === null ? 'Уточняется' : $option['min'].'–'.$option['max'].' дн.' }}</p>
                    </div>
                @endforeach
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
