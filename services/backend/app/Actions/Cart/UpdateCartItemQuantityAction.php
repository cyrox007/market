<?php

namespace App\Actions\Cart;

use App\Actions\Cart\Data\CartQuantityResult;
use App\Actions\Cart\Exceptions\CartItemNotFoundException;
use App\Actions\Cart\Exceptions\CartProductUnavailableException;
use App\Models\Product\Product;
use App\Services\Inventory\StockAvailabilityService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Vanilo\Cart\Events\CartUpdated;
use Vanilo\Cart\Contracts\CartItem;
use Vanilo\Cart\Contracts\Cart as CartContract;
use Vanilo\Cart\Facades\Cart;

/**
 * Устанавливает конечное количество позиции; со сменой вариации заменяет позицию.
 */
class UpdateCartItemQuantityAction
{
    public function __construct(
        protected CartQuantityPolicy $policy,
        protected StockAvailabilityService $stockAvailability,
    ) {
    }

    /**
     * @throws CartItemNotFoundException
     * @throws CartProductUnavailableException
     */
    public function execute(CartItem&Model $item, Product $product, int $requested, ?int $shippingLocationId): CartQuantityResult
    {
        return $this->update($item, $product, $requested, $shippingLocationId, null);
    }

    /** Internal same-SKU operation against an already resolved, locked guest cart. */
    public function executeForCart(CartContract $cart, CartItem&Model $item, Product $product, int $requested, ?int $shippingLocationId): CartQuantityResult
    {
        $owner = request()->attributes->get('cart_reservation_owner');
        if (DB::transactionLevel() === 0 || ! is_string($owner) || ! preg_match('/^[a-f0-9]{64}$/D', $owner)
            || $cart->user_id !== null || $cart->getState()->value() !== 'active'
            || (int)$item->cart_id !== (int)$cart->id || (int)$item->product_id !== (int)$product->id) {
            throw new \LogicException('Explicit quantity change requires the owned guest cart and same SKU.');
        }
        return $this->update($item, $product, $requested, $shippingLocationId, $cart);
    }

    private function update(CartItem&Model $item, Product $product, int $requested, ?int $shippingLocationId, ?CartContract $explicitCart): CartQuantityResult
    {
        $stock = $this->stockAvailability->resolveAvailableStock($product);
        $keepsProduct = (int) $item->product_id === (int) $product->getKey();

        $updatedInPlace = false;
        $result = DB::transaction(function () use ($item, $product, $requested, $stock, $keepsProduct, &$updatedInPlace, $explicitCart): CartQuantityResult {
            $locked = $item->newQuery()->whereKey($item->getKey())->lockForUpdate()->first();
            if (! $locked) {
                throw new CartItemNotFoundException();
            }

            $previous = (int) $locked->quantity;
            $otherQuantity = (int) ($explicitCart ?? Cart::model())->items()->byProduct($product)->where('id', '!=', $locked->id)->sum('quantity');
            $limit = $this->policy->limit($product, $requested, $otherQuantity, $stock);
            if ($limit->quantity <= 0) {
                throw new CartProductUnavailableException($stock);
            }

            // Та же позиция сохраняет id: фронт шлёт следующие изменения по нему
            if ($keepsProduct) {
                $locked->update(['quantity' => $limit->quantity, 'price' => $product->getPrice()]);
                $updated = $locked;
                $updatedInPlace = true;
            } else {
                Cart::removeItem($locked);
                $updated = Cart::addItem($product, $limit->quantity, [], true);
            }

            if (! $keepsProduct) { app(\App\Services\Inventory\CartStockReservations::class)->release((int) $locked->product_id); }
            app(\App\Services\Product\CartFulfillment::class)->rememberSelection($updated, $product);
            app(\App\Services\Product\CartFulfillment::class)->reserveCart($explicitCart);
            return new CartQuantityResult($updated, $requested, $limit->quantity, $previous, $stock, $limit->reason);
        }, 3);

        // Менеджер корзины держит загруженные позиции — освежаем после правки строки
        ($explicitCart ?? Cart::model())?->load('items');

        // Слушатели Vanilo пересчитывают корзину по CartUpdated — сообщаем о правке строки
        if ($updatedInPlace) {
            Event::dispatch(new CartUpdated($explicitCart ?? Cart::model()));
        }

        return $result;
    }
}
