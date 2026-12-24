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
        ]);
        if (array_diff(array_keys($request->all()), ['order_numbers']) !== []) {
            throw ValidationException::withMessages(['order_numbers' => 'Допустим только массив номеров заказов.']);
        }

        return response()->json(['data' => $updater->apply($data['order_numbers'])]);
    }
}
