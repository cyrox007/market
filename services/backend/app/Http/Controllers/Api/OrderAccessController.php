<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\OrderResource;
use App\Models\Order\Order;
use App\Models\Order\OrderStatus;
use App\Services\StaffNotifications\OrderCancellationRequestedEvent;
use App\Services\StaffNotifications\StaffNotifications;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use App\Services\Payment\SberbankPaymentAttempts;

class OrderAccessController
{
    private function order(Request $request, int $id): Order
    {
        $order = Order::findOrFail($id);
        $user = auth('sanctum')->user();
        $owner = $user && $order->user_id && (int) $order->user_id === (int) $user->id;
        $token = $request->header('X-Order-Token', '');
        $guest = app(\App\Services\Order\GuestOrderAccess::class)->valid($order, $token);
        abort_unless($owner || $guest, 403);
        return $order;
    }

    public function show(Request $request, int $id): \Illuminate\Http\JsonResponse
    {
        $order = $this->order($request, $id);
        return response()->json(['order' => new OrderResource($order->load(['items.product', 'statusHistory', 'additionalServices', 'address']))])
            ->header('Cache-Control', 'no-store, private');
    }

    public function refreshPaymentStatus(Request $request, int $id, SberbankPaymentAttempts $attempts): \Illuminate\Http\JsonResponse
    {
        $order = $this->order($request, $id);
        $pending = $order->payments()->where('status', 'pending')->whereNotNull('remote_id')
            ->whereHas('method', fn ($method) => $method->where('gateway', 'sberbank_acquiring'))->exists();
        if ($pending && Cache::add('sber-checkout-return:'.$id, true, 10)) {
            $attempts->reconcileOrder($order);
        }

        return $this->show($request, $id);
    }

    public function cancel(Request $request, int $id): \Illuminate\Http\JsonResponse
    {
        $order = $this->order($request, $id);
        $data = $request->validate(['reason' => 'nullable|string|max:1000']);
        DB::transaction(function () use ($order, $data): void {
            $locked = Order::lockForUpdate()->findOrFail($order->id);
            if (! $locked->canBeCancelled()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['order' => 'Срок прямой отмены истёк. Создайте обращение в поддержку.']);
            }
            $locked->changeStatus(OrderStatus::CANCELLED, $data['reason'] ?? 'Отменён покупателем.');
        });
        return response()->json(['order' => new OrderResource($order->fresh())])->header('Cache-Control', 'no-store, private');
    }

    public function requestCancellation(Request $request, int $id): \Illuminate\Http\JsonResponse
    {
        $order = $this->order($request, $id);
        $data = $request->validate(['reason' => 'required|string|min:3|max:1000']);
        DB::transaction(function () use ($order, $data): void {
            $locked = Order::lockForUpdate()->findOrFail($order->id);
            abort_if(! $locked->cooling_until || now()->lt($locked->cooling_until)
                || in_array($locked->status, ['cancelled', 'delivered'], true), 422);
            $created = DB::table('order_cancellation_requests')->insertOrIgnore(['order_id' => $order->id, 'reason' => $data['reason'],
                'status' => 'new', 'created_at' => now(), 'updated_at' => now()]);
            if ($created) {
                app(\App\Services\CustomerNotifications\OrderFacts::class)->cancellationRequested(
                    $locked, (int) $locked->cancellationRequest()->firstOrFail()->id,
                );
                $notifications = app(StaffNotifications::class);
                $event = $notifications->register(OrderCancellationRequestedEvent::CODE, (string) $locked->id, [
                    'order_id' => (int) $locked->id,
                ]);
                $notifications->dispatchAfterCommit($event->id);
            }
        });
        return response()->json(['request' => DB::table('order_cancellation_requests')->where('order_id', $order->id)->first()], 202)
            ->header('Cache-Control', 'no-store, private');
    }
}
