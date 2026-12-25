@php($image = $product->getFirstMedia('images'))
<span style="display: inline-flex; align-items: center; gap: 8px; min-width: 0">
    @if ($image)
        <img
            src="{{ $image->hasGeneratedConversion('thumb') ? $image->getUrl('thumb') : $image->getUrl() }}"
            alt=""
            width="32"
            height="32"
            loading="lazy"
            style="width: 32px; height: 32px; flex: 0 0 32px; object-fit: cover; border-radius: 4px"
        >
    @endif
    <span>
        {{ $product->name }}
        <small style="display: block; opacity: .75">
            @if (filled($product->sku)) SKU {{ $product->sku }} · @endif
            @if (filled($product->external_id)) Код 1С {{ $product->external_id }} · @endif
            @if ($product->is_sellable_bundle || $product->parentProduct?->is_sellable_bundle)
                Комплект · полная стоимость после выбора
            @else
                Базовая цена {{ number_format((float) $product->getRawOriginal('price'), 2, ',', ' ') }} ₽
            @endif
        </small>
    </span>
</span>
