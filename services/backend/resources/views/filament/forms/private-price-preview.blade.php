<x-filament::section heading="Расчёт цены по ссылке" compact>
    @if ($ordinary === null)
        <p class="text-sm text-warning-600 dark:text-warning-400" role="status">
            {{ $isBundle ? 'Не удалось рассчитать стоимость комплекта. Проверьте состав и цены составляющих.' : 'Не удалось определить обычную стоимость товара.' }}
        </p>
    @else
        <dl class="grid grid-cols-1 gap-3 text-sm sm:grid-cols-3">
            <div>
                <dt class="text-gray-500 dark:text-gray-400">{{ $isBundle ? 'Базовая стоимость комплекта' : 'Базовая стоимость товара' }}</dt>
                <dd class="font-semibold tabular-nums">{{ number_format($ordinary / 100, 2, ',', ' ') }} ₽</dd>
            </div>
            <div>
                <dt class="text-gray-500 dark:text-gray-400">Итоговая персональная цена</dt>
                <dd class="font-semibold tabular-nums">{{ $entered === null ? '—' : number_format($entered / 100, 2, ',', ' ').' ₽' }}</dd>
            </div>
            <div>
                <dt class="text-gray-500 dark:text-gray-400">Разница с обычной стоимостью</dt>
                <dd class="font-semibold tabular-nums">
                    @if ($difference === null)
                        —
                    @elseif ($difference === 0)
                        Совпадает с обычной стоимостью
                    @else
                        На {{ number_format(abs($difference) / 100, 2, ',', ' ') }} ₽ {{ $difference > 0 ? 'выше' : 'ниже' }}
                    @endif
                </dd>
            </div>
        </dl>
        @if ($aboveOrdinary)
            <p class="mt-3 text-sm text-warning-700 dark:text-warning-400" role="status">
                Цена по ссылке выше обычной стоимости. Покупатель заплатит указанную персональную цену при действующей ссылке.
            </p>
        @endif
        @if ($isBundle)
            <div class="mt-3 border-t border-gray-200 pt-3 dark:border-white/10">
                <h3 class="text-sm font-medium">Состав комплекта</h3>
                <ul class="mt-1 space-y-1 text-sm text-gray-600 dark:text-gray-400">
                    @foreach ($components as $component)
                        <li>
                            {{ $component['name'] }}
                            @if (filled($component['sku'])) · SKU {{ $component['sku'] }} @endif
                            · {{ $component['quantity_per_bundle'] }} шт.
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
        <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
            Справочная обычная стоимость для гостя без выбранного города и закрытой ссылки; публичные акции учтены. При действующем персональном предложении указанная цена товара или комплекта применяется без изменений независимо от региона, акций и иных ценовых правил. Доставка и дополнительные услуги рассчитываются отдельно.
        </p>
    @endif
</x-filament::section>
