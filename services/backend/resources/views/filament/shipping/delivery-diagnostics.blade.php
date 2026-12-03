<div class="space-y-4" x-on:keydown.enter="if ($event.target.matches('input')) $event.preventDefault()">
    <x-filament::section heading="Проверка условий доставки" description="Проверка без создания заказа и резерва. Укажите ID товара или ТП и идентификатор региона, города или здания из адресного справочника.">
        <div class="space-y-4">
            @if($this->warehouseContext !== null)
                <p>Проверяемый склад: <strong>{{ $this->warehouseName() }}</strong>. Другие источники не участвуют в этом расчёте.</p>
            @endif
            <p class="text-sm">Предварительная оценка без выбора региона цены товара и необязательных услуг; фактическая стоимость заказа может отличаться.</p>
            <label class="block">ID товара / ТП
                <x-filament::input.wrapper><x-filament::input type="number" min="1" wire:model.live.blur="productId" /></x-filament::input.wrapper>
                @error('productId') <span class="text-danger-600">{{ $message }}</span> @enderror
            </label>
            <label class="block">Идентификатор ГАР / адресного справочника
                <x-filament::input.wrapper><x-filament::input type="text" wire:model.live.blur="destinationId" /></x-filament::input.wrapper>
                @error('destinationId') <span class="text-danger-600">{{ $message }}</span> @enderror
            </label>
            <label class="block">Количество
                <x-filament::input.wrapper><x-filament::input type="number" min="1" max="100" wire:model.live.blur="quantity" /></x-filament::input.wrapper>
                @error('quantity') <span class="text-danger-600">{{ $message }}</span> @enderror
            </label>
            <x-filament::button type="button" wire:click="calculate" wire:loading.attr="disabled" wire:target="calculate">Рассчитать</x-filament::button>
            <span wire:loading wire:target="calculate">Выполняется расчёт…</span>
        </div>
    </x-filament::section>
    @if($result)
        <x-filament::section heading="Результат">
            <div class="space-y-3">
                <p>Совпавшие зоны: {{ implode(' → ', $result['zones']) ?: 'Нет общих зон' }}</p>
                <p>Приоритеты: {{ implode(' → ', $result['priorities']) ?: 'Прежняя политика выбора' }}</p>
                <p>{{ $this->warehouseContext === null ? 'Выбранный источник' : 'Результат по складу' }}: {{ $result['selected'] ?? 'Не найден' }}</p>
                @if($result['estimate']) <p>Расчёт для территории предварительный. Для точных условий укажите здание.</p> @endif
                @if($result['reason']) <p>{{ $result['reason'] }}</p> @endif
                @foreach($result['options'] as $option)
                    <div class="rounded-lg border p-3 dark:border-gray-700">
                        <p class="font-semibold">{{ $option['warehouse'] }} — {{ $option['direction'] }}</p>
                        <p>Стоимость: {{ $option['price'] === null ? 'Уточняется' : number_format($option['price'], 2, ',', ' ') . ' ₽' }}</p>
                        @if($option['requires_confirmation']) <p class="text-warning-600">Требуется подтверждение условий или срока поставки.</p> @endif
                        <p>Срок: {{ $option['min'] === null ? 'Уточняется' : $option['min'].'–'.$option['max'].' дн.' }}</p>
                    </div>
                @endforeach
            </div>
        </x-filament::section>
    @endif
</div>
