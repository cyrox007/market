<?php
namespace App\Services\Telegram;

use App\Actions\Cart\AddToCartAction;
use App\Models\Product\Product;
use App\Models\Shipping\ShippingLocation;
use App\Models\TelegramDialogue;
use App\Services\Inventory\CartStockReservations;
use App\Services\Pricing\PrivateOfferAccess;
use App\Services\Product\CartFulfillment;
use App\Services\Shipping\WarehouseCoverage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Vanilo\Cart\Contracts\Cart;
use Vanilo\Cart\Events\CartCreated;
use Vanilo\Cart\Events\CartDeleting;
use Vanilo\Cart\Models\CartProxy;

/** A dialogue owns an ordinary Vanilo guest cart, never a web session or a caller-supplied cart identifier. */
final class TelegramCart
{
    private const MAX_LINES = 20;
    public function add(TelegramDialogue $dialogue, int $skuId, string $expectedPrice): int
    {
        if (DB::transactionLevel() === 0) { throw new \LogicException('Telegram cart requires dialogue transaction.'); }
        $region = $this->region($dialogue);
        if (! $region) { throw ValidationException::withMessages(['cart' => 'Выберите регион.']); }
        $product = Product::query()->catalogItems()->soldSeparately()->whereKey($skuId)->lockForUpdate()->first();
        if (! $product) { throw ValidationException::withMessages(['cart' => 'Товар больше недоступен.']); }
        $this->scope($dialogue, $region, function () use ($product, $region, $expectedPrice): void {
            // Recheck the accepted price with the existing locked pricing path after locking the actual SKU.
            $attributes = request()->attributes;
            $had = $attributes->has('pricing_checkout_lock'); $prior = $attributes->get('pricing_checkout_lock');
            $attributes->set('pricing_checkout_lock', true);
            try {
                $composition = app(CartFulfillment::class)->composition($product);
                $price = $composition === null
                    ? app(\App\Services\Pricing\PricingEngine::class)->explain($product, $region, null, true)['price']
                    : app(\App\Services\Product\SellableBundle::class)->quote($composition['bundle_id'], $composition['primary_sku_id'], 1, $region)['subtotal'];
                if (number_format((float)$price, 2, '.', '') !== $expectedPrice) { throw ValidationException::withMessages(['price' => 'Цена изменилась.']); }
            } finally { if ($had) { $attributes->set('pricing_checkout_lock', $prior); } else { $attributes->remove('pricing_checkout_lock'); } }
        });
        $cart = $this->cart($dialogue, true);
        if ($cart->items()->count() >= self::MAX_LINES && ! $cart->items()->where('product_id', $skuId)->exists()) {
            throw ValidationException::withMessages(['cart' => 'Достигнут лимит позиций корзины Telegram.']);
        }
        return $this->scope($dialogue, $region, fn () => app(AddToCartAction::class)->executeForCart($cart, $product, 1, $region->id)->applied);
    }

    public function summary(TelegramDialogue $dialogue): array
    {
        $cart = $this->cart($dialogue, false);
        if (! $cart) { return ['count' => 0, 'subtotal' => 0.0, 'available' => true, 'items' => []]; }
        $items = $cart->items()->get();
        $count = (int) $items->sum('quantity');
        $products = Product::query()->catalogItems()->soldSeparately()->whereIn('id', $items->pluck('product_id')->unique())->get(['id', 'name'])->keyBy('id');
        $lines = $items->take(5)->map(fn ($item) => ['name' => $products->get($item->product_id)?->name ?? 'Товар недоступен', 'quantity' => (int)$item->quantity])->all();
        $region = $this->region($dialogue);
        if (! $region || $products->count() !== $items->pluck('product_id')->unique()->count()) {
            return ['count' => $count, 'subtotal' => null, 'available' => false, 'items' => $lines];
        }
        try {
            $priced = $this->scope($dialogue, $region, fn () => app(CartFulfillment::class)->pricedItems($items, $region));
            return ['count' => $count, 'subtotal' => round(collect($priced)->sum(fn ($row) => $row['price'] * $row['quantity']), 2), 'available' => true, 'items' => $lines];
        } catch (ValidationException) { return ['count' => $count, 'subtotal' => null, 'available' => false, 'items' => $lines]; }
    }

    public function release(TelegramDialogue $dialogue): void
    {
        if ($dialogue->reservation_owner) { $this->scope($dialogue, $this->region($dialogue), fn () => app(CartStockReservations::class)->release()); }
    }

    public function prune(TelegramDialogue $dialogue): void
    {
        $cart = $this->cart($dialogue, false);
        $this->release($dialogue);
        if ($cart) {
            Event::dispatch(new CartDeleting($cart));
            $cart->clear();
            $cart->delete();
        }
    }

    private function region(TelegramDialogue $dialogue): ?ShippingLocation
    {
        return $dialogue->region_id ? ShippingLocation::query()->whereKey($dialogue->region_id)->where('is_active', true)->where('type', 'region')->first() : null;
    }

    private function cart(TelegramDialogue $dialogue, bool $create): ?Cart
    {
        if ($dialogue->cart_id) {
            $cart = CartProxy::query()->whereKey($dialogue->cart_id)->whereNull('user_id')->where('state', 'active')->lockForUpdate()->first();
            if (! $cart || ! $dialogue->reservation_owner) {
                if ($create) { throw ValidationException::withMessages(['cart' => 'Корзина недоступна.']); }
                return null;
            }
            return $cart;
        }
        if (! $create) { return null; }
        $cart = CartProxy::create(['user_id' => null]);
        $dialogue->cart_id = $cart->id;
        $dialogue->reservation_owner = bin2hex(random_bytes(32));
        $dialogue->save();
        Event::dispatch(new CartCreated($cart));
        return $cart;
    }

    private function scope(TelegramDialogue $dialogue, ?ShippingLocation $region, callable $call): mixed
    {
        $attributes = request()->attributes;
        $values = ['pricing_customer' => null, 'cart_reservation_owner' => $dialogue->reservation_owner, 'warehouse_destination' => app(WarehouseCoverage::class)->destination($region)];
        $prior = [];
        foreach ($values as $key => $value) { $prior[$key] = [$attributes->has($key), $attributes->get($key)]; $attributes->set($key, $value); }
        try { return app(PrivateOfferAccess::class)->withoutGrants($call); }
        finally { foreach ($prior as $key => [$had, $value]) { if ($had) { $attributes->set($key, $value); } else { $attributes->remove($key); } } }
    }
}
