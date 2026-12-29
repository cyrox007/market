<?php

namespace App\Services\Integration;

use App\Models\Order\Order;
use Illuminate\Support\Facades\DB;

/** Both acknowledgements are external integration facts, not order/payment transitions. */
class OneCOrderStatusUpdater
{
    public function apply(array $numbers, string $stage = 'order'): array
    {
        abort_unless(in_array($stage, ['order', 'payment'], true), 422, 'Неизвестный вид подтверждения.');
        return DB::transaction(function () use ($numbers, $stage): array {
            // Current locking read for both phases; all batches lock in the same ID order.
            $orders = Order::query()->whereIn('number', $numbers)->orderBy('id')
                ->lockForUpdate()->get(['id', 'number', 'exported_to_1c', 'payment_exported_to_1c']);
            abort_unless($orders->count() === count($numbers) && array_diff($numbers, $orders->pluck('number')->all()) === [],
                404, 'Один или несколько заказов не найдены.');

            // Never let the second phase create the first implicitly, even in a mixed batch.
            if ($stage === 'payment') {
                abort_if($orders->contains(fn (Order $order): bool => ! $order->exported_to_1c),
                    409, 'Сначала подтвердите приём заказа в 1С.');
            }
            $column = $stage === 'order' ? 'exported_to_1c' : 'payment_exported_to_1c';
            $pending = $orders->reject(fn (Order $order): bool => $order->{$column} === true)->modelKeys();
            if ($pending !== []) {
                // A completed phase can be repeated regardless of later status. Each new
                // acknowledgement remains subject to the original server eligibility barrier.
                $eligible = Order::query()->whereKey($pending)->eligibleForOneCExport()
                    ->orderBy('id')->lockForUpdate()->pluck('id');
                abort_unless($eligible->count() === count($pending), 409, 'Один или несколько заказов ещё не допущены к выгрузке.');

                // Only the selected service flag, no model events/timestamps/history/payment/stock.
                Order::withoutTimestamps(fn () => Order::query()->whereKey($pending)->update([$column => true]));
                foreach ($orders as $order) {
                    if (in_array($order->id, $pending, true)) {
                        $order->{$column} = true;
                    }
                }
            }
            $byNumber = $orders->keyBy('number');
            return [
                'orders' => array_map(fn (string $number): array => [
                    'number' => $number,
                    'exported_to_1c' => (bool) $byNumber[$number]->exported_to_1c,
                    'payment_exported_to_1c' => $byNumber[$number]->payment_exported_to_1c,
                ], $numbers),
                // Counts refer to the selected stage, not to financial payments.
                'marked_count' => count($pending),
                'already_exported_count' => count($numbers) - count($pending),
            ];
        }, 3);
    }
}
