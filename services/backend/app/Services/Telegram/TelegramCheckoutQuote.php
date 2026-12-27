<?php
namespace App\Services\Telegram;

use App\Models\Payment\PaymentMethod;
use App\Models\Product\Product;
use App\Models\Shipping\ShippingLocation;
use App\Models\TelegramDialogue;
use App\Services\Address\AddressDirectoryClient;
use App\Services\Address\AddressHierarchy;
use App\Services\Address\DeliveryAddressResolver;
use App\Services\Address\FulfillmentAddress;
use App\Services\Address\LocalityGeoDirectory;
use App\Services\Order\CheckoutPriceIdentity;
use App\Services\Payment\Contracts\PaymentMethodAvailabilityInterface;
use App\Services\Product\BundlePricing;
use App\Services\Product\CartFulfillment;
use App\Services\Shipping\CustomerDestinationResolver;
use App\Services\Shipping\WarehouseDeliveryQuote;
use App\Services\Shipping\WarehousePickup;
use Illuminate\Validation\ValidationException;
use Vanilo\Cart\Contracts\Cart;

/** A bounded adapter to existing address/quote/pricing services. No order creation here. */
final class TelegramCheckoutQuote
{
    public function __construct(private TelegramCart $cart) {}

    public function cashAvailable(TelegramDialogue $dialogue): bool
    {
        $region = ShippingLocation::query()->whereKey($dialogue->region_id)->where('type', 'region')->where('is_active', true)->first();
        return $region !== null && $this->cash($region);
    }

    private function cash(ShippingLocation $region): bool
    {
        return app(PaymentMethodAvailabilityInterface::class)->getAvailablePaymentMethods($region)->contains(fn (PaymentMethod $m) => $m->code === 'cash' && $m->gateway === 'manual' && $m->isGloballyActive());
    }

    public function candidates(string $mode, string $query): array
    {
        $query = trim($query);
        if (mb_strlen($query) < 2 || mb_strlen($query) > 120 || preg_match('/[\p{Cc}\p{Cf}]/u', $query)) {
            throw ValidationException::withMessages(['address' => 'Уточните адрес.']);
        }
        $rows = $mode === 'delivery' ? app(AddressDirectoryClient::class)->searchBuildings($query, 5)
            : app(LocalityGeoDirectory::class)->search(null, $query);
        $result = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ($mode === 'delivery' ? ($row['kind'] ?? null) !== 'building' : ! AddressHierarchy::isLocality($row))) { continue; }
            $id = $row['externalId'] ?? null; $label = $row['label'] ?? $row['name'] ?? null;
            if (! is_string($id) || ! preg_match('/^(?:\d{13,32}|[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/iD', $id)
                || ! is_string($label) || ! trim($label)) { continue; }
            $result[] = ['id' => $id, 'label' => $label];
            if (count($result) >= 5) { break; }
        }
        return $result;
    }

    public function address(TelegramDialogue $dialogue, string $mode, string $directoryId): string
    {
        if ($mode === 'delivery') {
            $resolved = app(DeliveryAddressResolver::class)->resolve($directoryId);
            $snapshot = $resolved['address_snapshot'];
            $locality = AddressHierarchy::locality($snapshot);
            $region = collect($snapshot['path'] ?? [])->firstWhere('kind', 'region');
            $locality = $locality ? [...$locality, 'regionKladrCode' => $region['kladrCode'] ?? null, 'regionExternalId' => $region['externalId'] ?? null] : null;
            $label = $snapshot['label'] ?? null;
        } else {
            $locality = app(LocalityGeoDirectory::class)->find($directoryId);
            $label = $locality['label'] ?? $locality['name'] ?? null;
        }
        $mapping = $locality ? app(CustomerDestinationResolver::class)->resolve($locality) : null;
        $location = isset($mapping['id']) ? ShippingLocation::query()->whereKey($mapping['id'])->where('is_active', true)->first() : null;
        if (! $location || ! in_array((int)$dialogue->region_id, array_map('intval', $location->getAncestorsIds()), true) || ! is_string($label) || $label === '') {
            throw ValidationException::withMessages(['region' => 'Адрес не соответствует выбранному региону.']);
        }
        return $label;
    }

    public function pickupOptions(TelegramDialogue $dialogue, string $directoryId): array
    {
        $this->address($dialogue, 'pickup', $directoryId);
        return $this->cart->forCheckout($dialogue, function (Cart $cart, ShippingLocation $region) use ($directoryId): array {
            $items = $this->items($cart);
            $pickup = app(WarehousePickup::class);
            return array_slice(array_values(array_filter($pickup->options(app(WarehouseDeliveryQuote::class)->cartLines($items), $pickup->customerPoint($directoryId)), fn ($option) => empty($option['requires_source_confirmation']))), 0, 5);
        });
    }

    /** Exact same price identity and fulfillment calculation as common order creation. */
    public function quote(TelegramDialogue $dialogue, array $selection): array
    {
        $mode = $selection['delivery_type'] ?? null;
        if (! in_array($mode, ['delivery', 'pickup'], true)) { throw ValidationException::withMessages(['delivery' => 'Выберите способ получения.']); }
        $directoryId = $mode === 'delivery' ? ($selection['directory_external_id'] ?? null) : ($selection['pickup_directory_external_id'] ?? null);
        if (! is_string($directoryId) || ! $directoryId) { throw ValidationException::withMessages(['address' => 'Выберите адрес.']); }
        $label = $this->address($dialogue, $mode, $directoryId);
        return $this->cart->forCheckout($dialogue, function (Cart $cart, ShippingLocation $region) use ($selection, $mode, $directoryId, $label): array {
            if (! $this->cash($region)) { throw ValidationException::withMessages(['payment_method' => 'Оплата наличными недоступна.']); }
            $selection['region_id'] = $region->id;
            $selection['payment_method'] = 'cash';
            $cartItems = $cart->items()->get();
            $items = $this->items($cart);
            $priced = app(CartFulfillment::class)->pricedItems($items, $region);
            $identity = app(CheckoutPriceIdentity::class);
            $subtotal = $identity->subtotal($priced);
            $lines = app(WarehouseDeliveryQuote::class)->cartLines($items);
            if ($mode === 'delivery') {
                $quote = app(WarehouseDeliveryQuote::class)->calculate($directoryId, $lines, $region, [...$selection,
                    '_cart_subtotal' => $subtotal, 'allow_multi_warehouse' => false, 'allow_component_backorder' => false,
                    '_priced_unit_prices' => app(BundlePricing::class)->unitPrices($priced)]);
                if (! $quote['available'] || empty($quote['selected']) || ! empty($quote['selected']['warehouse_allocations'])) {
                    throw ValidationException::withMessages(['delivery' => 'Доставка всей корзины одним складом недоступна.']);
                }
                $selected = $quote['selected'];
                $selection['warehouse_id'] = $selected['warehouse_id'];
                $selected['address_directory'] = app(FulfillmentAddress::class)->snapshot($quote['address']['address_snapshot'], $selection['delivery_details'] ?? []);
                $label = $selected['address_directory']['label'] ?? $label;
            } else {
                $pickup = app(WarehousePickup::class);
                $selected = $pickup->select((int)($selection['warehouse_id'] ?? 0), isset($selection['store_id']) ? (int)$selection['store_id'] : null, $lines, $pickup->customerPoint($directoryId));
                if (! empty($selected['requires_source_confirmation'])) {
                    throw ValidationException::withMessages(['delivery' => 'Самовывоз после перемещения пока доступен на сайте.']);
                }
                $label = $selected['address_directory']['label'] ?? $selected['address'] ?? $label;
            }
            $delivery = (float)$selected['delivery_cost']; $assembly = (float)$selected['assembly_cost'];
            $services = (float)($selected['additional_services_cost'] ?? 0);
            $fulfillment = round($delivery + $assembly + $services, 2);
            $products = Product::query()->catalogItems()->soldSeparately()->whereIn('id', $cartItems->pluck('product_id'))->get(['id','name','sku'])->keyBy('id');
            $amounts = collect($priced)->groupBy('cart_item_id')->map(fn ($rows) => $identity->subtotal($rows->all()));
            $display = $cartItems->map(fn ($item) => ['name' => $products->get($item->product_id)->name, 'sku' => $products->get($item->product_id)->sku,
                'quantity' => (int)$item->quantity, 'subtotal' => $amounts->get($item->id, 0)])->all();
            return ['selection' => $selection, 'subtotal' => $subtotal, 'pricing_signature' => $identity->signature($priced),
                'fulfillment_cost' => $fulfillment, 'fulfillment_signature' => TelegramFulfillmentIdentity::signature($selected, $selection),
                'delivery_cost' => $delivery, 'assembly_cost' => $assembly, 'additional_services_cost' => $services,
                'total' => round($subtotal + $fulfillment, 2), 'address' => $label, 'lines' => $display,
                'assembly_available' => (bool)($selected['service_options']['assembly']['available'] ?? false),
                'assembly_required' => (bool)($selected['service_options']['assembly']['required'] ?? false),
                'assembly_selected' => (bool)($selected['requires_assembly'] ?? false),
                'estimate' => ($mode === 'delivery' ? ($selected['delivery']['label'] ?? null) : ($selected['ready']['label'] ?? null))];
        });
    }

    private function items(Cart $cart): iterable
    {
        $raw = $cart->items()->get();
        $ids = $raw->pluck('product_id')->unique();
        if ($raw->isEmpty() || Product::query()->catalogItems()->soldSeparately()->whereIn('id', $ids)->count() !== $ids->count()
            || $raw->contains(fn ($item) => filled($item->configuration['private_offer_hash'] ?? null))) {
            throw ValidationException::withMessages(['cart' => 'Состав корзины изменился. Уточните товары.']);
        }
        return app(CartFulfillment::class)->expand($raw);
    }
}
