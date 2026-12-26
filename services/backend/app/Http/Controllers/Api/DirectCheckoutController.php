<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Shipping\ShippingLocation;
use App\Services\Order\DirectCheckout;
use App\Services\Product\ProductColors;
use App\Services\Pricing\PricingEngine;
use App\Services\Product\SellableBundle;
use App\Models\Product\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DirectCheckoutController extends Controller
{
    public function __invoke(Request $request, DirectCheckout $checkout, PricingEngine $pricing): JsonResponse
    {
        if ($request->exists('prepared_offer_id')) {
            $data=$request->validate(['prepared_offer_id'=>'required|integer|min:1', 'region_id'=>'nullable|integer|exists:shipping_locations,id',
                'items'=>'prohibited','product_id'=>'prohibited','variant_id'=>'prohibited','bundle_id'=>'prohibited','primary_sku_id'=>'prohibited','quantity'=>'prohibited','price'=>'prohibited']);
            $service=app(\App\Services\Order\PreparedOfferCheckout::class);
            $result=$service->withoutCartReservations(fn()=>$service->quote((int)$data['prepared_offer_id'],ShippingLocation::find($data['region_id']??null)));
            return response()->json($result['public'])->header('Cache-Control','no-store, private');
        }
        $data = $request->validate([
            'product_id' => 'required_without:bundle_id|integer', 'variant_id' => 'nullable|integer',
            'bundle_id' => 'sometimes|integer', 'primary_sku_id' => 'nullable|integer',
            'quantity' => 'required|integer|min:1|max:1000',
            'region_id' => 'nullable|integer|exists:shipping_locations,id',
        ]);
        if (isset($data['bundle_id'])) {
            $region = ShippingLocation::find($data['region_id'] ?? null);
            $quote = app(SellableBundle::class)->quote(
                (int) $data['bundle_id'], isset($data['primary_sku_id']) ? (int) $data['primary_sku_id'] : null,
                (int) $data['quantity'], $region
            );
            $colors = app(ProductColors::class);
            $chosenSku = Product::findOrFail($data['primary_sku_id'] ?? $data['bundle_id']);
            // Preserve the physical items[] submit contract; colors are display-only.
            $parts = $quote['priced_components'] ?? [];
            $componentSkus = Product::query()->whereIn('id', array_column($parts, 'product_id'))
                ->with(ProductColors::EAGER)->get()->keyBy('id');
            $quote['priced_components'] = array_map(
                fn (array $part): array => [...$part, 'colors' => ($sku = $componentSkus->get($part['product_id']))
                    ? $colors->rows($sku) : []],
                $parts
            );
            return response()->json([
                'mode' => 'direct_bundle_checkout',
                ...$quote,
                'colors' => $colors->rows($chosenSku),
                'submit_endpoint' => '/api/v1/orders',
                'message' => 'Проверьте склад и оформите весь комплект одной покупкой.',
            ]);
        }
        $item = $checkout->items([$data])->first();
        if ($item->buyable->is_sellable_bundle || $item->buyable->parentProduct?->is_sellable_bundle) {
            throw \Illuminate\Validation\ValidationException::withMessages(['product_id' => 'Этот товар продаётся комплектом. Выберите покупку комплекта.']);
        }
        if ($item->buyable->isSoldOnlyInBundle()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['product_id' => 'Товар «'.$item->buyable->name.'» продаётся только в составе комплекта.']);
        }
        $lines = app(\App\Services\Product\CartFulfillment::class)->pricedItems([$item], ShippingLocation::find($data['region_id'] ?? null));
        $price = $lines[0];

        return response()->json([
            'mode' => 'direct_checkout',
            'items' => [['product_id' => $item->product_id, 'quantity' => $item->quantity]],
            'colors' => app(ProductColors::class)->rows($item->buyable),
            'pricing_signature' => app(\App\Services\Order\CheckoutPriceIdentity::class)->signature($lines),
            'unit_price' => $price['price'], 'subtotal' => round($price['price'] * $item->quantity, 2),
            'submit_endpoint' => '/api/v1/orders',
            'message' => 'Перейдите к оформлению заказа. Корзина не изменена; заказ ещё не создан.',
        ]);
    }
}
