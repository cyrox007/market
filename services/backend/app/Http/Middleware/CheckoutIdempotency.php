<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Support\Facades\Log;

class CheckoutIdempotency
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('post') || $request->is('*/orders/one-click')) { return $next($request); }
        return $this->attempt($request, $next);
    }

    /** Internal, already scoped guest subject: no browser session or payment gateway response. */
    public function handleTelegram(Request $request, Closure $next): Response
    {
        $owner = $request->attributes->get('cart_reservation_owner');
        if (request() !== $request || ! $request->isMethod('post') || $request->hasSession() || $request->user() !== null
            || ! is_string($owner) || ! preg_match('/^[a-f0-9]{64}$/D', $owner) || DB::transactionLevel() === 0) {
            return response()->json(['message' => 'Не удалось подтвердить корзину.'], 422);
        }
        return $this->attempt($request, $next, true);
    }

    private function attempt(Request $request, Closure $next, bool $telegram = false): Response
    {
        $key = $request->header('Idempotency-Key');
        if ($key === null) {
            return response()->json(['message' => 'Передайте уникальный Idempotency-Key для оформления заказа.'], 422);
        }
        if (! is_string($key) || strlen($key) < 16 || strlen($key) > 128) { abort(422, 'Invalid Idempotency-Key'); }
        $owner = app(\App\Services\Inventory\CartStockReservations::class)->owner();
        $input = json_encode($request->all(), JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | ($telegram ? JSON_THROW_ON_ERROR : 0));
        $fingerprint = $telegram ? hash_hmac('sha256', $input, (string) config('app.key')) : hash('sha256', $input);
        $hash = hash('sha256', ($telegram ? 'telegram:' : '').$owner.':'.$key);
        DB::beginTransaction();
        try {
            DB::table('checkout_attempts')->insertOrIgnore(['key_hash' => $hash, 'owner_hash' => $owner,
                'fingerprint' => $fingerprint, 'created_at' => now(), 'updated_at' => now()]);
            $attempt = DB::table('checkout_attempts')->where('key_hash', $hash)->lockForUpdate()->first();
            if (! hash_equals($attempt->fingerprint, $fingerprint)) { DB::rollBack(); return response()->json(['message' => 'Ключ оформления использован для другого заказа.'], 409); }
            if ($attempt->response) {
                $data = json_decode(Crypt::decryptString($attempt->response), true, 512, JSON_THROW_ON_ERROR);
                if ($telegram) {
                    $data = $this->telegramResult($data, (int) $attempt->order_id);
                    DB::commit();
                    return response()->json($data, 201)->header('Idempotency-Replayed', 'true')->header('Cache-Control', 'no-store, private');
                }
                if ($order = \App\Models\Order\Order::find($attempt->order_id)) {
                    $data['order'] = (new \App\Http\Resources\OrderResource($order->load(['items.product', 'statusHistory', 'address'])))->resolve($request);
                    if (! $order->canPayOnline()) { unset($data['gateway_client_config']); }
                }
                DB::commit();
                return $this->withSberConfig($data)->header('Idempotency-Replayed', 'true')->header('Cache-Control', 'no-store, private');
            }
            $response = $next($request);
            if ($response->getStatusCode() >= 400) { DB::rollBack(); return $response; }
            $data = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
            if ($telegram) {
                $data = $this->telegramResult($data, (int) ($data['order']['id'] ?? 0));
                $response = response()->json($data, 201)->header('Cache-Control', 'no-store, private');
            }
            DB::table('checkout_attempts')->where('id', $attempt->id)->update(['order_id' => $data['order']['id'] ?? null,
                'response' => Crypt::encryptString($response->getContent()), 'updated_at' => now()]);
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            if ($telegram) {
                Log::warning('Telegram checkout attempt failed.', ['failure_type' => $e::class]);
                return response()->json(['message' => 'Не удалось завершить оформление.'], 500);
            }
            throw $e;
        }
        if ($telegram) { return $response; }
        // Never put a bank call or its result inside the checkout transaction.
        $order = \App\Models\Order\Order::find($data['order']['id'] ?? null);
        return $order?->getPaymentGateway() === 'sberbank_acquiring'
            ? $this->withSberConfig($data)->header('Cache-Control', 'no-store, private')
            : $response;
    }

    private function telegramResult(array $data, int $orderId): array
    {
        $order = \App\Models\Order\Order::whereKey($orderId)->where('source', 'telegram')->whereNull('user_id')->where('guest_checkout', true)->lockForUpdate()->first();
        if (! $order || ($data['order']['id'] ?? null) !== (int) $order->id || ($data['order']['number'] ?? null) !== $order->number) {
            throw new \LogicException('Invalid Telegram checkout result.');
        }
        return ['order' => ['id' => (int) $order->id, 'number' => $order->number], 'message' => 'Заказ успешно создан'];
    }

    private function withSberConfig(array $data): Response
    {
        $order = \App\Models\Order\Order::find($data['order']['id'] ?? null);
        if ($order?->getPaymentGateway() === 'sberbank_acquiring') {
            unset($data['gateway_client_config']);
            if ($order->canPayOnline()) {
                try {
                    $config = app(\App\Services\Payment\SberbankPaymentAttempts::class)->config($order, false);
                    if ($config) { $data['gateway_client_config'] = $config; }
                    else { $data['payment_registration_pending'] = true; }
                } catch (\Throwable $e) {
                    report($e);
                    Log::channel('payments')->error('Форма оплаты Сбера недоступна после оформления: '.$e->getMessage(), ['order_id' => $order->id, 'exception' => $e]);
                    $data['payment_registration_pending'] = true;
                }
            }
            $data['order'] = (new \App\Http\Resources\OrderResource($order->fresh()->load([
                'items.product.taxons', 'address', 'statusHistory.user', 'shippingLocation',
                'shippingMethod.carrier', 'deliveryHandlingType', 'additionalServices',
            ])))->resolve(request());
        }
        return response()->json($data, 201);
    }
}
