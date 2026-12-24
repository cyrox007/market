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
        $data = $request->validate([
            'directory_external_id' => 'required|string|max:128',
            'items' => 'sometimes|array|min:1|max:50',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.variant_id' => 'nullable|integer|exists:products,id',
            'items.*.quantity' => 'required|integer|min:1|max:1000',
        ]);
        $lines = app(FulfillmentLines::class)->resolve($data['items'] ?? $quotes->cartLines(Cart::getItems()));
        if (! $lines) {
            throw ValidationException::withMessages(['cart' => 'Корзина пуста.']);
        }

        return response()->json(['pickup' => array_map(
            fn (array $option): array => \Illuminate\Support\Arr::except($option, ['warehouse_fingerprint', 'store_fingerprint']),
            $pickup->options($lines, $this->point($pickup, $data['directory_external_id'])),
        )]);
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
