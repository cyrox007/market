<?php

namespace App\Actions\Cart;

use App\Actions\Cart\Data\CartQuantityResult;
use App\Actions\Cart\Exceptions\CartProductUnavailableException;
use App\Models\Product\Product;
use App\Services\Inventory\StockAvailabilityService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Vanilo\Cart\Events\CartUpdated;
use Vanilo\Cart\Contracts\Cart as CartContract;
use Vanilo\Cart\Facades\Cart;

/**
 * Кладёт товар в корзину; для товара, который уже в ней, прибавляет количество к той же позиции.
 */
class AddToCartAction
{
    public function __construct(
        protected CartQuantityPolicy $policy,
        protected StockAvailabilityService $stockAvailability,
    ) {
    }

    /**
     * @throws CartProductUnavailableException
     */
    public function execute(Product $product, int $requested, ?int $shippingLocationId): CartQuantityResult
    {
        return $this->add($product, $requested, $shippingLocationId, null);
    }

    /** Explicit internal cart subject; caller must resolve and lock its owner first. No web session is fabricated. */
    public function executeForCart(CartContract $cart, Product $product, int $requested, ?int $shippingLocationId): CartQuantityResult
    {
        if (DB::transactionLevel() === 0 || ! is_string($owner = request()->attributes->get('cart_reservation_owner'))
            || ! preg_match('/^[a-f0-9]{64}$/D', $owner) || $cart->user_id !== null || $cart->getState()->value() !== 'active') {
            throw new \LogicException('Explicit cart requires an existing owner transaction.');
        }
        return $this->add($product, $requested, $shippingLocationId, $cart);
    }

    private function add(Product $product, int $requested, ?int $shippingLocationId, ?CartContract $explicitCart): CartQuantityResult
    {
        \App\Services\Catalog\Transfer\OzonTransfer::requirePriceForPurchase($product);
        if ($product->isSoldOnlyInBundle()) {
            throw ValidationException::withMessages(['product_id' => 'Товар «'.$product->name.'» продаётся только в составе комплекта.']);
        }
        $stock = $this->stockAvailability->resolveAvailableStock($product);

        $updatedInPlace = false;
        $result = DB::transaction(function () use ($product, $requested, $stock, &$updatedInPlace, $explicitCart): CartQuantityResult {
            // Позицию ищем в базе под блокировкой: снимок корзины в памяти мог устареть
            $offer = app(\App\Services\Pricing\PrivateOfferAccess::class)->grants()->get($product->id);
            $sameSku = ($explicitCart ?? Cart::model())?->items()->byProduct($product)->lockForUpdate()->get() ?? collect();
            $item = $sameSku->first(fn ($row) => (($row->configuration ?? [])['private_offer_hash'] ?? null) === $offer?->token_hash);
            $previous = $item ? (int) $item->quantity : 0;
            $otherQuantity = (int) $sameSku->sum('quantity') - $previous;

            $limit = $this->policy->limit($product, $requested, $previous + $otherQuantity, $stock);
            if ($limit->quantity <= 0) {
                throw new CartProductUnavailableException($stock);
            }

            if ($item) {
                $item->update(['quantity' => $previous + $limit->quantity, 'price' => $product->getPrice()]);
                $updatedInPlace = true;
            } else {
                $params = ['attributes' => ['configuration' => ['private_offer_hash' => $offer?->token_hash]]];
                $item = $explicitCart ? $explicitCart->addItem($product, $limit->quantity, $params, true) : Cart::addItem($product, $limit->quantity, $params, true);
            }

            app(\App\Services\Product\CartFulfillment::class)->rememberSelection($item, $product);
            app(\App\Services\Product\CartFulfillment::class)->reserveCart($explicitCart);
            return new CartQuantityResult($item, $requested, $limit->quantity, $previous, $stock, $limit->reason);
        }, 3);

        // Менеджер корзины держит загруженные позиции — освежаем после правки строки
        ($explicitCart ?? Cart::model())?->load('items');

        // Слушатели Vanilo пересчитывают корзину по CartUpdated — сообщаем о правке строки
        if ($updatedInPlace || $explicitCart) {
            Event::dispatch(new CartUpdated($explicitCart ?? Cart::model()));
        }

        return $result;
    }
}
