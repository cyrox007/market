<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Integration\OneCOrderStatusUpdater;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class OneCOrderStatusController extends Controller
{
    public function update(Request $request, OneCOrderStatusUpdater $updater): JsonResponse
    {
        $data = $request->validate([
            'order_numbers' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'order_numbers.*' => ['required', 'string', 'max:100', 'regex:/\AORD[0-9]{14,}\z/', 'distinct:strict'],
            'acknowledgement' => ['sometimes', 'required', 'string', 'in:order,payment'],
        ]);
        if (array_diff(array_keys($request->all()), ['order_numbers', 'acknowledgement']) !== []) {
            throw ValidationException::withMessages(['order_numbers' => 'Допустимы номера заказов и вид подтверждения order/payment.']);
        }

        // Keep the legacy response shape for an omitted stage. Explicit stage
        // clients receive both independent flags.
        $result = $updater->apply($data['order_numbers'], $data['acknowledgement'] ?? 'order');
        if (! isset($data['acknowledgement'])) {
            foreach ($result['orders'] as &$order) {
                unset($order['payment_exported_to_1c']);
            }
            unset($order);
        }
        return response()->json(['data' => $result]);
    }
}
