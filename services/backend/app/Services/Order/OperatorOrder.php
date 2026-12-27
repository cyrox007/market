<?php

namespace App\Services\Order;

use App\Models\Order\Order;
use App\Models\Order\OrderStatus;
use App\Support\Integration\OrderOneCSyncDispatcher;
use App\Support\PhoneNumber;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Operator vocabulary and guarded fulfillment actions, independent of legacy shipping. */
class OperatorOrder
{
    public function paymentLabel(Order $order): string
    {
        $payments = $order->relationLoaded('payments') ? $order->payments : $order->payments()->get();
        if ($payments->contains(fn ($p) => $p->getRawOriginal('status') === 'paid' && (float) $p->amount_paid >= (float) $order->total)) { return 'Оплачено'; }
        if ($payments->contains(fn ($p) => $p->getRawOriginal('status') === 'partially_refunded')) { return 'Возвращено частично'; }
        if ($payments->contains(fn ($p) => $p->getRawOriginal('status') === 'refunded')) { return 'Возвращено'; }
        if ($payments->contains(fn ($p) => (float) $p->amount_paid > 0)) { return 'Оплачено частично'; }
        return in_array($order->checkoutPaymentMethod?->gateway, ['raiffeisen_ecom', 'raiffeisen_acquiring', 'sberbank_acquiring'], true)
            ? 'Ожидается оплата' : 'Оплата при получении';
    }

    public function warehouse(Order $order): string
    {
        $saved = $order->fulfillment_snapshot ?? [];
        if (! empty($saved['requires_source_confirmation'])) {
            return ($saved['source_warehouse_name'] ?? 'Склад-источник').' → '.($saved['name'] ?? 'Пункт выдачи');
        }
        return $saved['warehouse_name'] ?? $saved['name'] ?? $saved['warehouse_external_id'] ?? 'Не указан в сохранённом заказе';
    }

    public function address(Order $order): string
    {
        return $order->address_snapshot ?: ($order->checkout_snapshot['address']['full_address']
            ?? $order->fulfillment_snapshot['address_directory']['label'] ?? 'Не указан в сохранённом заказе');
    }

    public function integrationLabel(Order $order): string
    {
        if ($order->status === 'cancelled' && ! $order->integration_sent_at) { return 'Не требуется: заказ отменён'; }
        if ($order->cooling_until && now()->lt($order->cooling_until)) { return 'Будет передан после окончания ожидания'; }
        return match ($order->integration_state) {
            'sent' => 'Передан в систему учёта', 'failed' => 'Ошибка передачи — требуется проверка',
            'queued' => 'Ожидает передачи', default => 'Ещё не передан',
        };
    }

    public function next(Order $order): ?array
    {
        if ($order->cooling_until && now()->lt($order->cooling_until)) { return null; }
        if ($order->status === 'manager_processing' && ! empty($order->fulfillment_snapshot['requires_source_confirmation'])
            && empty($order->fulfillment_snapshot['pickup_source_confirmed'])) {
            return ['status' => 'assembling', 'label' => 'Согласовать перемещение'];
        }
        return match ($order->status) {
            'assembling', 'accepted' => ['status' => 'assembled', 'label' => 'Заказ собран'],
            'assembled' => $order->delivery_type === 'pickup'
                ? ['status' => 'delivered', 'label' => 'Выдан покупателю']
                : ['status' => 'shipped', 'label' => 'Передан в доставку'],
            'shipped' => ['status' => 'in_transit', 'label' => 'Курьер выехал'],
            'in_transit' => ['status' => 'delivered', 'label' => 'Доставлен покупателю'],
            default => null,
        };
    }

    public function instruction(Order $order): string
    {
        if ($order->status === 'manager_processing') {
            if (! empty($order->fulfillment_snapshot['requires_source_confirmation'])) {
                return 'Товар зарезервирован на складе-источнике. Согласуйте фактическое перемещение и срок выдачи, затем подтвердите подготовку заказа.';
            }
            return $order->cooling_until && now()->lt($order->cooling_until)
                ? 'Покупатель может отменить заказ до '.$order->cooling_until->format('d.m.Y H:i').'. Затем система автоматически проверит оплату и передаст заказ в сборку.'
                : 'Время ожидания истекло. Система должна проверить оплату и обработать заказ. Если статус не меняется, сообщите администратору.';
        }
        if ($order->status === 'cancelled') { return 'Заказ отменён. При полученной оплате проверьте возврат. Возобновление этого заказа запрещено.'; }
        if ($order->status === 'delivered') { return 'Заказ завершён. Возврат товара и денег оформляется отдельно.'; }
        if ($this->blockedReason($order)) { return $this->blockedReason($order); }
        return $this->next($order) ? 'Подтверждайте следующее действие только после его фактического выполнения.' : 'Исторический статус заказа. Для обработки обратитесь к администратору.';
    }

    public function blockedReason(Order $order): ?string
    {
        if (! $this->next($order)) { return null; }
        if ((in_array($order->checkoutPaymentMethod?->gateway, ['raiffeisen_ecom', 'raiffeisen_acquiring', 'sberbank_acquiring'], true)
            || $this->next($order)['status'] === 'delivered') && ! app(OrderCooling::class)->isPaid($order)) {
            return 'Сначала подтвердите получение оплаты. Банковскую оплату подтверждает банк; оплату при получении — оператор.';
        }
        return null;
    }

    public function advance(int $id, string $expected, int $userId): void
    {
        DB::transaction(function () use ($id, $expected, $userId): void {
            $order = Order::lockForUpdate()->findOrFail($id);
            \Illuminate\Support\Facades\Gate::authorize('update', $order);
            $next = $this->next($order);
            if (! $next || $next['status'] !== $expected) {
                throw ValidationException::withMessages(['status' => 'Заказ уже изменился. Обновите страницу и проверьте следующее действие.']);
            }
            if ($reason = $this->blockedReason($order)) {
                throw ValidationException::withMessages(['payment' => $reason]);
            }
            $confirmSource = $order->status === 'manager_processing'
                && ! empty($order->fulfillment_snapshot['requires_source_confirmation']);
            if ($confirmSource) {
                $snapshot = $order->fulfillment_snapshot;
                if (($snapshot['stock_state'] ?? null) !== 'reserved') {
                    throw ValidationException::withMessages(['status' => 'Резерв склада-источника отсутствует.']);
                }
                foreach (collect($snapshot['items'])->sortBy('product_id') as $item) {
                    $stock = \App\Models\Inventory\ProductWarehouseStock::where('warehouse_id', $snapshot['warehouse_id'])
                        ->where('product_id', $item['product_id'])->lockForUpdate()->first();
                    if (! $stock || $stock->quantity < $item['quantity'] || $stock->reserved_quantity < $item['quantity']) {
                        throw ValidationException::withMessages(['status' => 'Резерв/остаток склада-источника требует сверки.']);
                    }
                }
                $snapshot['pickup_source_confirmed'] = true;
                $order->update(['fulfillment_snapshot' => $snapshot]);
            }
            $order->changeStatus(OrderStatus::from($expected), $next['label'], $userId);
            if ($confirmSource) {
                DB::afterCommit(fn () => \App\Support\Integration\OrderOneCSyncDispatcher::dispatch($order->id));
            }
        });
    }

    public function cancel(int $id, string $reason, bool $afterDeadline = false): void
    {
        DB::transaction(function () use ($id, $reason, $afterDeadline): void {
            $order = Order::lockForUpdate()->findOrFail($id);
            \Illuminate\Support\Facades\Gate::authorize('update', $order);
            if ($afterDeadline) {
                abort_unless(auth()->user()?->hasRole('super_admin'), 403);
                if (in_array($order->status, ['cancelled', 'delivered'], true) || mb_strlen(trim($reason)) < 3) {
                    throw ValidationException::withMessages(['reason' => 'Укажите причину. Завершённый или отменённый заказ повторно отменять нельзя.']);
                }
            } elseif (! $order->canBeCancelled()) {
                throw ValidationException::withMessages(['status' => 'Время прямой отмены истекло. Требуется решение по обращению покупателя.']);
            }
            $order->changeStatus(OrderStatus::CANCELLED, $reason, auth()->id());
            if ($afterDeadline) {
                $request = $order->cancellationRequest()->where('status', '!=', 'resolved')->first();
                if ($request) {
                    $request->update(['status' => 'resolved', 'resolution' => 'Заказ отменён: '.$reason]);
                    app(\App\Services\CustomerNotifications\OrderFacts::class)->cancellationReviewed($order, (int) $request->id, true);
                }
            }
        });
    }

    public function contactVersion(Order $order): string
    {
        return hash_hmac('sha256', serialize($order->only(['id', 'contact_name', 'contact_phone', 'contact_email', 'comment'])), (string) config('app.key'));
    }

    public function updateContacts(int $id, array $data): void
    {
        DB::transaction(function () use ($id, $data): void {
            $order = Order::lockForUpdate()->findOrFail($id);
            Gate::authorize('update', $order);
            if (! is_string($data['contact_version'] ?? null) || ! hash_equals($this->contactVersion($order), $data['contact_version'])) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'contact_name' => 'Контакты заказа изменились после открытия формы. Скопируйте введённые данные и сравните с актуальной карточкой.',
                ]);
            }
            $order->fill(Arr::only($data, ['contact_name', 'contact_phone', 'contact_email', 'comment']));
            $order->contact_phone = PhoneNumber::normalize($order->contact_phone);
            if (! $order->isDirty()) {
                return;
            }
            $order->save();
            if ($order->integration_sent_at) {
                OrderOneCSyncDispatcher::dispatch($order);
            }
        });
    }

    public function reviewCancellation(int $id, array $data): void
    {
        DB::transaction(function () use ($id, $data): void {
            $order = Order::lockForUpdate()->findOrFail($id);
            Gate::authorize('update', $order);
            $request = $order->cancellationRequest()->firstOrFail();
            $previous = $request->status;
            $request->update(Arr::only($data, ['status', 'resolution']));
            if ($previous !== 'resolved' && $request->status === 'resolved') {
                app(\App\Services\CustomerNotifications\OrderFacts::class)->cancellationReviewed($order, (int) $request->id);
            }
        });
    }
}
