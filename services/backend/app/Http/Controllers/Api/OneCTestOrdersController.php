<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order\OrderStatus;
use App\Services\Integration\OneCTestOrders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class OneCTestOrdersController extends Controller
{
    public function index(Request $request, OneCTestOrders $orders): JsonResponse
    {
        $filters = $request->validate([
            'order_id' => 'sometimes|integer|min:1', 'number' => 'sometimes|string|max:100',
            'exported_to_1c' => 'sometimes|in:true,false,1,0',
            'payment_exported_to_1c' => 'sometimes|in:true,false,1,0,unknown',
            'status' => 'sometimes|string|max:255', 'created_from' => 'sometimes|date_format:Y-m-d',
            'created_to' => 'sometimes|date_format:Y-m-d', 'cooling_from' => 'sometimes|date_format:Y-m-d',
            'cooling_to' => 'sometimes|date_format:Y-m-d', 'delivery_type' => 'sometimes|in:delivery,pickup',
            'payment_method' => 'sometimes|string|max:100', 'after_id' => 'sometimes|integer|min:0',
            'snapshot_max_id' => 'sometimes|integer|min:0', 'limit' => 'sometimes|integer|min:1|max:100',
        ]);
        $statuses = isset($filters['status']) ? array_map('trim', explode(',', $filters['status'])) : [];
        if (array_diff($statuses, array_column(OrderStatus::cases(), 'value')) !== []) {
            throw ValidationException::withMessages(['status' => 'Неизвестный статус.']);
        }
        foreach (['created', 'cooling'] as $field) {
            if (isset($filters[$field.'_from'], $filters[$field.'_to']) && $filters[$field.'_from'] > $filters[$field.'_to']) {
                throw ValidationException::withMessages([$field.'_to' => 'Дата окончания должна быть не раньше даты начала.']);
            }
        }

        // Apply the same finite-list and two-ACK semantics exclusively to the
        // two synthetic snapshots (no business models or production queries).
        $rows = collect($orders->all())->filter(function (array $row) use ($request, $filters, $statuses): bool {
            if (! isset($filters['exported_to_1c']) && ! isset($filters['payment_exported_to_1c'])
                && ! isset($filters['order_id']) && ! isset($filters['number'])
                && $row['payment_exported_to_1c']) {
                return false;
            }
            foreach (['exported_to_1c', 'payment_exported_to_1c'] as $flag) {
                if (isset($filters[$flag]) && ($filters[$flag] === 'unknown' || $row[$flag] !== $request->boolean($flag))) {
                    return false;
                }
            }
            if ((isset($filters['order_id']) && $row['id'] !== (int) $filters['order_id'])
                || (isset($filters['number']) && $row['number'] !== $filters['number'])
                || ($statuses !== [] && ! in_array($row['status'], $statuses, true))
                || (isset($filters['delivery_type']) && $row['delivery']['type'] !== $filters['delivery_type'])
                || (isset($filters['payment_method']) && $row['payment']['method_code'] !== $filters['payment_method'])) {
                return false;
            }
            foreach (['created' => 'created_at', 'cooling' => 'cooling_until'] as $name => $column) {
                $date = substr($row[$column], 0, 10);
                if ((isset($filters[$name.'_from']) && $date < $filters[$name.'_from'])
                    || (isset($filters[$name.'_to']) && $date > $filters[$name.'_to'])) {
                    return false;
                }
            }

            return true;
        });
        $snapshotMaxId = (int) ($filters['snapshot_max_id'] ?? ($rows->max('id') ?? 0));
        $afterId = (int) ($filters['after_id'] ?? 0);
        if ($afterId > $snapshotMaxId && $snapshotMaxId !== 0) {
            throw ValidationException::withMessages(['after_id' => 'after_id не может превышать snapshot_max_id.']);
        }
        $limit = (int) ($filters['limit'] ?? 50);
        $rows = $rows->filter(fn ($row) => $row['id'] > $afterId && $row['id'] <= $snapshotMaxId)->sortBy('id')->values();
        $page = $rows->take($limit);
        $hasMore = $rows->count() > $limit;

        return response()->json(['data' => $page->values()->all(), 'meta' => [
            'limit' => $limit, 'snapshot_max_id' => $snapshotMaxId,
            'next_after_id' => $hasMore ? $page->last()['id'] : null, 'has_more' => $hasMore,
            'as_of' => now()->toISOString(), 'mode' => 'list', 'test_mode' => true,
        ]]);
    }

    public function update(Request $request, OneCTestOrders $orders): JsonResponse
    {
        $data = $request->validate([
            'order_numbers' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'order_numbers.*' => ['required', 'string', 'max:100', 'regex:/\ATEST-1C-20261229-[0-9]{3}\z/', 'distinct:strict'],
            'acknowledgement' => ['sometimes', 'required', 'string', 'in:order,payment'],
        ]);
        if (array_diff(array_keys($request->all()), ['order_numbers', 'acknowledgement']) !== []) {
            throw ValidationException::withMessages(['order_numbers' => 'Допустимы номера тестовых заказов и вид подтверждения order/payment.']);
        }
        $result = $orders->acknowledge($data['order_numbers'], $data['acknowledgement'] ?? 'order');
        if (! isset($data['acknowledgement'])) {
            foreach ($result['orders'] as &$order) {
                unset($order['payment_exported_to_1c']);
            }
            unset($order);
        }

        return response()->json(['data' => $result]);
    }
}
