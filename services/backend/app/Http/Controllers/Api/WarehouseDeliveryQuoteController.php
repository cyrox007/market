<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Address\Address;
use App\Models\Shipping\ShippingLocation;
use App\Services\Shipping\WarehouseDeliveryQuote;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vanilo\Cart\Facades\Cart;

class WarehouseDeliveryQuoteController extends Controller
{
    public function __invoke(Request $request, WarehouseDeliveryQuote $quotes): JsonResponse
    {
        if ($request->exists('prepared_offer_id')) {
            $service=app(\App\Services\Order\PreparedOfferCheckout::class);
            return $service->withoutCartReservations(fn()=>$this->quote($request,$quotes));
        }
        return $this->quote($request,$quotes);
    }

    private function quote(Request $request, WarehouseDeliveryQuote $quotes): JsonResponse
    {
        $data = $request->validate([
            'prepared_offer_id' => 'sometimes|required|integer|min:1',

            'directory_external_id' => 'required_without:address_id|string|max:128',
            'address_id' => 'required_without:directory_external_id|integer',
            'region_id' => ['nullable', \Illuminate\Validation\Rule::exists('shipping_locations', 'id')->where('is_active', true)],
            'items' => 'sometimes|array|min:1|max:50',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.variant_id' => 'nullable|integer|exists:products,id',
            'items.*.quantity' => 'required|integer|min:1|max:1000',
            'bundle_id' => 'nullable|integer|exists:products,id',
            'primary_sku_id' => 'nullable|integer|exists:products,id',
            'bundle_quantity' => 'required_with:bundle_id|integer|min:1|max:1000',
            'warehouse_id' => 'nullable|integer|exists:warehouses,id',
            'requires_assembly' => 'sometimes|boolean',
            'delivery_handling_type_id' => 'nullable|integer|exists:delivery_handling_types,id',
            'delivery_floor' => 'nullable|integer|min:1|max:20',
            'additional_services' => 'sometimes|array|max:20',
            'additional_services.*.id' => 'required|integer|distinct|exists:additional_services,id',
            'additional_services.*.price' => 'prohibited',
        ]);
        $prepared=isset($data['prepared_offer_id']);
        if ($prepared) $request->validate(['items'=>'prohibited','bundle_id'=>'prohibited','primary_sku_id'=>'prohibited','bundle_quantity'=>'prohibited','price'=>'prohibited']);
        $id = $data['directory_external_id'] ?? null;
        if (! empty($data['address_id'])) {
            abort_unless($request->user(), 401);
            $address = Address::where('user_id', $request->user()->id)->findOrFail($data['address_id']);
            if ($id && $id !== $address->directory_external_id) {
                throw \Illuminate\Validation\ValidationException::withMessages(['address_id' => 'Сохранённый адрес не совпадает с выбранным.']);
            }
            $id = $address->directory_external_id;
        }
        if (! $id) {
            return response()->json(['message' => 'Выберите здание из справочника.'], 422);
        }
        try {
            $isBundle = isset($data['bundle_id']);
            if ($isBundle) {
                $composition = app(\App\Services\Product\SellableBundle::class)->composition(
                    (int) $data['bundle_id'],
                    isset($data['primary_sku_id']) ? (int) $data['primary_sku_id'] : null,
                    (int) $data['bundle_quantity']
                );
                app(\App\Services\Product\SellableBundle::class)->assertMatches($composition, $data['items'] ?? []);
            }
            $cartItems = $prepared || isset($data['items']) ? null : Cart::getItems();
            if ($cartItems !== null && $cartItems->isEmpty()) {
                return response()->json(['available' => false, 'subtotal' => 0, 'selected' => null, 'options' => [],
                    'priced_cart_items' => [], 'cart_composition_signature' => app(\App\Services\Order\CheckoutPriceIdentity::class)->compositionSignature([]),
                    'message' => 'Корзина пуста.', 'errors' => ['cart' => ['Корзина пуста.']]], 422);
            }
            $lines = $prepared ? [] : (isset($data['items']) ? app(\App\Services\Shipping\FulfillmentLines::class)->resolve($data['items']) : $quotes->cartLines($cartItems));
            // Direct checkout and the cart must use the same PricingEngine as final order creation.
            // Never trust client totals; price the resolved concrete SKU lines on the server.
            $region = isset($data['region_id']) ? ShippingLocation::find($data['region_id']) : null;
            $preparedQuote = $prepared ? app(\App\Services\Order\PreparedOfferCheckout::class)->quote((int)$data['prepared_offer_id'],$region) : null;
            if ($prepared) $lines=$preparedQuote['public']['items'];
            $pricingItems = $prepared ? $preparedQuote['physical'] : (isset($data['items'])
                ? app(\App\Services\Order\DirectCheckout::class)->items($lines)
                : $cartItems);
            $pricedItems = $prepared ? $preparedQuote['priced'] : app(\App\Services\Product\CartFulfillment::class)->pricedItems($pricingItems, $region, $isBundle ? $composition : null);
            $data['_cart_subtotal'] = $prepared ? app(\App\Services\Order\CheckoutPriceIdentity::class)->subtotal($pricedItems) : collect($pricedItems)->sum(fn ($line) => $line['price'] * $line['quantity']);
            $data['_priced_unit_prices'] = app(\App\Services\Product\BundlePricing::class)->unitPrices($pricedItems);
            $result = $quotes->calculate($id, $lines, $region,
                array_merge($data, [
                    'preview' => $prepared || isset($data['items']),
                    // Direct checkout already limits multiple lines to a single
                    // kit. The quote endpoint also accepts explicit bundle ids.
                    'allow_multi_warehouse' => true,
                    'allow_component_backorder' => $isBundle,
                ]));
            if ($prepared) {
                $result['prepared_offer']=$preparedQuote['public'];
            } elseif (isset($data['items'])) {
                $result['priced_components'] = app(\App\Services\Product\SellableBundle::class)->pricedComponents($pricedItems);
            } else {
                $result['priced_cart_items'] = app(\App\Services\Product\CartFulfillment::class)->pricedCartItems($pricingItems, $pricedItems);
                $result['cart_composition_signature'] = app(\App\Services\Order\CheckoutPriceIdentity::class)->compositionSignature($pricedItems);
            }
            $result['pricing_signature'] = app(\App\Services\Order\CheckoutPriceIdentity::class)->signature($pricedItems, $isBundle ? $composition : null);
        } catch (\Illuminate\Validation\ValidationException | \Symfony\Component\HttpKernel\Exception\HttpException $error) {
            throw $error;
        } catch (\RuntimeException $error) {
            report($error);

            return response()->json(['message' => 'Адресный справочник временно недоступен.', 'code' => 'address_directory_unavailable', 'availability_confirmed' => false], 503);
        }

        $response = response()->json((new \App\Http\Resources\WarehouseDeliveryQuoteResource($result))->resolve($request), $result['available'] || $prepared || isset($data['items']) ? 200 : 422);
        return $prepared ? $response->header('Cache-Control', 'no-store, private') : $response;
    }
}
