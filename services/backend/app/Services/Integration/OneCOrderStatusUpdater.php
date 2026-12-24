<?php

namespace App\Services\Integration;

use App\Models\Order\Order;
use Illuminate\Support\Facades\DB;

/** Подтверждение выгрузки не является переходом состояния заказа. */
class OneCOrderStatusUpdater
{
    public function apply(array $numbers): array
    {
        return DB::transaction(function () use ($numbers): array {
            // Сначала блокируем все запрошенные заказы; повтор не создаёт побочных эффектов.
            $orders = Order::query()->whereIn('number', $numbers)->orderBy('id')
                ->lockForUpdate()->get(['id', 'number', 'exported_to_1c']);
            abort_unless($orders->count() === count($numbers) && array_diff($numbers, $orders->pluck('number')->all()) === [],
                404, 'Один или несколько заказов не найдены.');

            $pending = $orders->reject(fn (Order $order): bool => $order->exported_to_1c)->modelKeys();
            if ($pending !== []) {
                // Уже подтверждённые записи идемпотентны, даже если изменился их статус.
                // Для новых отметок действует тот же барьер, что и для GET.
                $eligible = Order::query()->whereKey($pending)->eligibleForOneCExport()
                    ->orderBy('id')->lockForUpdate()->pluck('id');
                abort_unless($eligible->count() === count($pending), 409, 'Один или несколько заказов ещё не допущены к выгрузке.');

                // ORM-пакетная запись только служебного флага, без business lifecycle,
                // observers, изменения updated_at, истории, оплаты и резервов.
                Order::withoutTimestamps(fn () => Order::query()->whereKey($pending)->update(['exported_to_1c' => true]));
            }

            return [
                'orders' => array_map(fn (string $number): array => [
                    'number' => $number,
                    'exported_to_1c' => true,
                ], $numbers),
                'marked_count' => count($pending),
                'already_exported_count' => count($numbers) - count($pending),
            ];
        }, 3);
    }
}
