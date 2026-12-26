<x-filament::section heading="Итог персонального предложения" compact>
    @php
        $cents = 0;
        foreach ($rows as $row) {
            $price = $row['price'] ?? null;
            $quantity = filter_var($row['quantity'] ?? null, FILTER_VALIDATE_INT);
            if (is_numeric($price) && is_finite((float) $price) && $price > 0 && $price <= 99999999.99 && $quantity && $quantity <= 1000 && $quantity > 0) {
                $cents += (int) round((float) $price * 100) * $quantity;
            }
        }
    @endphp
    <p class="text-xl font-semibold tabular-nums">{{ number_format($cents / 100, 2, ',', ' ') }} ₽</p>
    <p class="text-sm text-gray-500 dark:text-gray-400">Доставка, подъём и сборка рассчитываются отдельно после выбора адреса. Состав сохраняется одной персональной ссылкой.</p>
</x-filament::section>
