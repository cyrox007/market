<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Shipping\FulfillmentLines;
use App\Services\Shipping\WarehouseDeliveryQuote;
use App\Services\Shipping\WarehousePickup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Vanilo\Cart\Facades\Cart;

class WarehousePickupController extends Controller
{
    public function __invoke(Request $request, WarehousePickup $pickup, WarehouseDeliveryQuote $quotes): JsonResponse
    {
        if ($request->exists('prepared_offer_id')) {
            $service=app(\App\Services\Order\PreparedOfferCheckout::class);
            return $service->withoutCartReservations(fn()=>$this->options($request,$pickup,$quotes));
        }
        return $this->options($request,$pickup,$quotes);
    }

    private function options(Request $request, WarehousePickup $pickup, WarehouseDeliveryQuote $quotes): JsonResponse
    {
        $data = $request->validate([
            'prepared_offer_id'=>'sometimes|required|integer|min:1',

            'directory_external_id' => 'required|string|max:128',
            'items' => 'sometimes|array|min:1|max:50',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.variant_id' => 'nullable|integer|exists:products,id',
            'items.*.quantity' => 'required|integer|min:1|max:1000',
        ]);
        if (isset($data['prepared_offer_id'])) {
            $request->validate(['items'=>'prohibited','bundle_id'=>'prohibited','price'=>'prohibited']);
            $prepared=app(\App\Services\Order\PreparedOfferCheckout::class)->quote((int)$data['prepared_offer_id'],null);
            $lines=$prepared['public']['items'];
        } else $lines = app(FulfillmentLines::class)->resolve($data['items'] ?? $quotes->cartLines(Cart::getItems()));
        if (! $lines) {
            throw ValidationException::withMessages(['cart' => 'Корзина пуста.']);
        }

        $response = response()->json(['pickup' => array_map(
            fn (array $option): array => \Illuminate\Support\Arr::except($option, ['warehouse_fingerprint', 'store_fingerprint']),
            $pickup->options($lines, $this->point($pickup, $data['directory_external_id'])),
        ), ...(isset($prepared) ? ['prepared_offer'=>$prepared['public']] : [])]);
        return isset($prepared) ? $response->header('Cache-Control','no-store, private') : $response;
    }

    private function point(WarehousePickup $pickup, string $directoryExternalId): ?array
    {
        try {
            return $pickup->customerPoint($directoryExternalId);
        } catch (RuntimeException $error) {
            report($error);
            throw new HttpResponseException(response()->json(['message' => 'Адресный справочник временно недоступен.', 'code' => 'address_directory_unavailable', 'availability_confirmed' => false], 503));
        }
    }
}
