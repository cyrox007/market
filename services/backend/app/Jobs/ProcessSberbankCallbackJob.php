<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Contracts\Gateway\GatewayLoggerInterface;
use App\Support\Integration\OrderOneCSyncDispatcher;
use App\Models\Order\Order;
use App\Models\Order\OrderStatus;
use App\Payment\Gateways\SberbankAcquiringGateway;
use App\Services\Payment\SberbankAcquiringClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Request;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Vanilo\Payment\Models\PaymentProxy;
use Vanilo\Payment\Processing\PaymentResponseHandler;

/**
 * Обработка callback от Сбербанка (POST: mdOrder, orderNumber, operation, status).
 */
class ProcessSberbankCallbackJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    private ?array $auditContext = null;

    public function middleware(): array
    {
        return [new \App\Jobs\Middleware\WithActivityAuditContext('bank', $this->auditContext)];
    }

    public int $tries = 3;

    public int $backoff = 30;

    private const GATEWAY_ID = 'sberbank_acquiring';

    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        private readonly array $payload
    ) {
        $this->auditContext = \App\Services\Audit\AuditExecutionContext::capture('bank');
        $this->queue = 'default';
    }

    public function handle(GatewayLoggerInterface $gatewayLog): void
    {
        if (! $this->reconcile($gatewayLog) && $this->job !== null) {
            $this->release(30);
        }
    }

    /** False means that a conclusive bank state could not be obtained. */
    public function reconcile(GatewayLoggerInterface $gatewayLog): bool
    {
        $requestIp = $this->payload['_request_ip'] ?? null;
        $payloadClean = array_diff_key($this->payload, array_flip(['_request_ip', '_request_user_agent']));

        $mdOrder = $payloadClean['mdOrder'] ?? $payloadClean['orderId'] ?? null;
        $orderNumber = $payloadClean['orderNumber'] ?? $payloadClean['order_number'] ?? null;

        if (empty($mdOrder) && empty($orderNumber)) {
            Log::warning('ProcessSberbankCallbackJob: missing mdOrder and orderNumber', [
                'payload_keys' => array_keys($payloadClean),
            ]);
            $gatewayLog->log(self::GATEWAY_ID, 'callback_rejected', 'Callback без mdOrder/orderNumber', [
                'payload_keys' => array_keys($payloadClean),
                'ip' => $requestIp,
            ], null, 'payment', 'warning');

            return true;
        }

        $order = $this->resolveOrder($mdOrder, $orderNumber);
        if (!$order) {
            Log::warning('ProcessSberbankCallbackJob: order not found', [
                'mdOrder' => $mdOrder,
                'orderNumber' => $orderNumber,
            ]);
            $gatewayLog->log(self::GATEWAY_ID, 'callback_rejected', 'Заказ не найден по callback', [
                'md_order' => $mdOrder,
                'order_number' => $orderNumber,
                'ip' => $requestIp,
            ], null, 'payment', 'warning');

            return true;
        }

        // Resolve the exact attempt, not the newest payment of the order.
        $payments = $order->payments()->get();
        $payment = $mdOrder
            ? $payments->first(fn ($p) => (string) $p->remote_id === (string) $mdOrder)
            : $payments->first(fn ($p) => ($p->data['sberbank_registration']['number'] ?? null) === $orderNumber);
        if ($mdOrder && ! $payment && is_string($mdOrder) && \Illuminate\Support\Str::isUuid($mdOrder)) {
            $candidate = $payments->first(fn ($p) => ($p->data['sberbank_registration']['number'] ?? null) === $orderNumber
                && ($p->data['sberbank_registration']['state'] ?? null) === 'submitted');
            if ($candidate && app(\App\Services\Payment\SberbankPaymentAttempts::class)->recover($order, $candidate, $mdOrder)) {
                $payment = $candidate->fresh();
            }
        }
        if (! $mdOrder && ! $payment && $payments->count() === 1) {
            $payment = $payments->first();
        }

        if (!$payment) {
            Log::warning('ProcessSberbankCallbackJob: payment not found', ['order_id' => $order->id]);
            $gatewayLog->log(self::GATEWAY_ID, 'callback_rejected', 'Платёж не найден для заказа ' . $order->number, [
                'order_id' => $order->id,
                'order_number' => $order->number,
                'ip' => $requestIp,
            ], $order, 'payment', 'warning');

            return true;
        }

        // A bank payment must already be bound to this order. An orderNumber
        // alone is not a safe payment identifier (registration retries may share
        // that order). Fail closed when registration did not persist remote_id.
        $boundRemoteId = trim((string) ($payment->remote_id ?? ''));
        if ($boundRemoteId === '' || ($mdOrder && ! hash_equals($boundRemoteId, (string) $mdOrder))) {
            $gatewayLog->log(self::GATEWAY_ID, 'callback_rejected', 'Идентификатор банка не совпадает с платёжной записью',
                ['order_id' => $order->id, 'payment_id' => $payment->id], $payment, 'payment', 'warning');
            return true;
        }

        $gateway = $payment->getMethod()->getGateway();
        if (!$gateway instanceof SberbankAcquiringGateway) {
            Log::channel('payments')->warning('Уведомление Сбера: платёж оплачен не через Сбер', ['payment_id' => $payment->id]);

            return true;
        }

        $gatewayLog->log(self::GATEWAY_ID, 'callback_received', 'Получен callback по заказу ' . $order->number, [
            'order_id' => $order->id,
            'order_number' => $order->number,
            'md_order' => $mdOrder,
            'operation' => $payloadClean['operation'] ?? null,
            'status' => $payloadClean['status'] ?? null,
            'amount' => (float) $payment->getAmount(),
            'contact_email' => $order->contact_email,
            'ip' => $requestIp,
        ], $payment, 'payment', 'info');

        if (in_array((string) $payment->getRawOriginal('status'), ['paid', 'refunded', 'partially_refunded'], true)) { return true; }

        // --- Р-1: обратная сверка статуса у банка. Callback — лишь триггер;
        // факт оплаты определяется прямым запросом getOrderStatusExtended, а НЕ полями callback.
        $bank = app(SberbankAcquiringClient::class)->getOrderStatusExtended(
            $boundRemoteId,
            (string) ($orderNumber ?? $order->number)
        );

        if ($bank === []) {
            // Банк не ответил (недоступен или не заданы креды) — оплату НЕ подтверждаем (fail-safe).
            $gatewayLog->log(self::GATEWAY_ID, 'callback_unverified', 'Статус не подтверждён банком (getOrderStatusExtended не ответил) — оплата не проведена', [
                'order_id' => $order->id,
                'order_number' => $order->number,
                'md_order' => $mdOrder,
                'ip' => $requestIp,
            ], $payment, 'payment', 'warning');

            return false;
        }

        // No errorCode is not proof of success; bank replies must be complete.
        // Bank integers must be integral values, not fractional strings/floats
        // silently truncated into a valid status or a matching amount.
        $errorCode = filter_var($bank['errorCode'] ?? null, FILTER_VALIDATE_INT);
        $bankOrderStatus = filter_var($bank['orderStatus'] ?? null, FILTER_VALIDATE_INT);
        $bankAmount = filter_var($bank['amount'] ?? null, FILTER_VALIDATE_INT);
        $errorCode = $errorCode !== false && $errorCode !== null ? $errorCode : -1;
        $bankOrderStatus = $bankOrderStatus !== false && $bankOrderStatus !== null ? $bankOrderStatus : -1;
        $bankAmount = $bankAmount !== false && $bankAmount !== null && $bankAmount > 0
            ? $bankAmount : 0; // Сбер отвечает в КОПЕЙКАХ
        $expectedAmount = (int) round(((float) $payment->getAmount()) * 100);

        // Bank status 2 with EXACT amount is the only authoritative proof of
        // payment. A missing amount must not confirm payment either.
        $paid = ($errorCode === 0 && $bankOrderStatus === 2
            && $bankAmount > 0 && $bankAmount === $expectedAmount);

        if ($errorCode === 0 && $bankOrderStatus === 2 && ! $paid) {
            $gatewayLog->log(self::GATEWAY_ID, 'callback_rejected', 'Сумма банка не совпадает с заказом: ' . $bankAmount . ' коп vs ' . $expectedAmount . ' коп — оплата не проведена', [
                'order_id' => $order->id,
                'order_number' => $order->number,
                'bank_amount' => $bankAmount,
                'expected_amount' => $expectedAmount,
                'bank_order_status' => $bankOrderStatus,
                'ip' => $requestIp,
            ], $payment, 'payment', 'warning');

            return false;
        }

        // Обновление платежа/заказа — по ДОВЕРЕННОМУ статусу банка, а не по телу callback.
        // 0/1/5 = registered/authorized/in authentication, not a bank refusal.
        // 3/6 = reversed/declined, 4 = refunded and handled by refund flow.
        if ($errorCode !== 0 || $bankOrderStatus === 4) {
            $gatewayLog->log(self::GATEWAY_ID, 'callback_unverified',
                'Неподтверждённый или возвращённый статус банка — платёж не меняем',
                ['order_id' => $order->id, 'bank_order_status' => $bankOrderStatus, 'error_code' => $errorCode],
                $payment, 'payment', 'warning');
            return false;
        }
        // A pending/authorized transaction must not overwrite a terminal local
        // status. Authorization or active authentication is not safe to cancel.
        if (! in_array($bankOrderStatus, [2, 3, 6], true)) {
            Log::channel('payments')->info('Платёж Сбера ещё не завершён', ['order_id' => $order->id, 'payment_id' => $payment->id, 'bank_order_status' => $bankOrderStatus]);
            return $bankOrderStatus === 0;
        }
        $failed = in_array($bankOrderStatus, [3, 6], true);
        // Sber's depositedDate is Unix milliseconds. Capture it only from
        // the already verified successful bank status, never from callback.
        $bankPaidAt = null;
        $deposited = filter_var($bank['depositedDate'] ?? null, FILTER_VALIDATE_INT);
        if ($paid && is_int($deposited) && $deposited > 0
            && $deposited <= now()->addMinutes(5)->getTimestamp() * 1000
            && $payment->created_at && $deposited >= $payment->created_at->copy()->subMinutes(5)->getTimestamp() * 1000
            && (! isset($bank['orderId']) || $bank['orderId'] === $boundRemoteId)) {
            $bankPaidAt = \Illuminate\Support\Carbon::createFromTimestampMsUTC($deposited)->format('Y-m-d H:i:s');
        }
        $trustedPayload = [
            'operation' => $paid ? 'deposited' : ($failed ? 'declined' : 'pending'),
            'status' => $paid ? 1 : ($failed ? 0 : 'PENDING'),
            'amount' => $paid ? round($bankAmount / 100, 2) : 0.0,
            'mdOrder' => $boundRemoteId,
            'orderNumber' => $order->number,
            'actionCode' => $bank['actionCode'] ?? null,
            'message' => $bank['actionCodeDescription'] ?? $bank['errorMessage'] ?? null,
        ];
        $request = Request::create('/', 'POST', [], [], [], [], json_encode($trustedPayload));
        $request->headers->set('Content-Type', 'application/json');

        \Illuminate\Support\Facades\DB::transaction(function () use ($gateway, $payment, $order, $request, $gatewayLog, $requestIp, $payloadClean, $bankPaidAt): void {
        $order = Order::lockForUpdate()->findOrFail($order->id);
        $payment = $payment->newQuery()->lockForUpdate()->findOrFail($payment->id);
        if ((string) $payment->remote_id !== (string) $request->json('mdOrder')
            || in_array((string) $payment->getRawOriginal('status'), ['paid', 'refunded', 'partially_refunded'], true)) { return; }
        if ($payment->getStatus()->equals(\Vanilo\Payment\Models\PaymentStatusProxy::DECLINED()) && $request->json('operation') === 'declined') { return; }
        $alreadyPaid = app(\App\Services\Order\OrderCooling::class)->isPaid($order);
        $response = $gateway->processPaymentResponse($request, ['payment' => $payment]);

        $customerFacts = app(\App\Services\CustomerNotifications\OrderFacts::class);
        $beforePayment = $response->wasSuccessful() ? $customerFacts->paymentState($order) : null;
        $handler = new PaymentResponseHandler($payment, $response);
        $handler->writeResponseToHistory();
        $handler->updatePayment();
        if ($response->wasSuccessful() && $bankPaidAt !== null) {
            // Only an additional recorded fact; do not trigger payment events.
            \Illuminate\Support\Facades\DB::table('payments')->where('id', $payment->id)
                ->whereNull('bank_paid_at')->update(['bank_paid_at' => $bankPaidAt]);
        }
        if ($beforePayment !== null) { $customerFacts->paymentConfirmed($order, $beforePayment); }

        if ($response->getTransactionId()) {
            $payment->remote_id = $response->getTransactionId();
            $payment->save();
        }
        if (! $alreadyPaid && $response->wasSuccessful() && $order instanceof \Vanilo\Contracts\Payable && $response->getTransactionId()) {
            $order->setPayableRemoteId($response->getTransactionId());
        }

        $handler->fireEvents();
        app(\App\Services\Order\OrderRefundTasks::class)->ensure($order->fresh());

        if ($response->wasSuccessful()) {
            $gatewayLog->log(self::GATEWAY_ID, 'callback_success', 'Оплата получена: заказ ' . $order->number . ', сумма ' . (float) $payment->getAmount() . ' ₽', [
                'order_id' => $order->id,
                'order_number' => $order->number,
                'amount' => (float) $payment->getAmount(),
                'remote_id' => $response->getTransactionId(),
                'contact_email' => $order->contact_email,
                'ip' => $requestIp,
            ], $payment, 'payment', 'info');

            if ($alreadyPaid) {
                $gatewayLog->log(self::GATEWAY_ID, 'duplicate_settlement_review', 'Вторая подтверждённая оплата заказа: требуется сверка и возврат излишка',
                    ['order_id' => $order->id, 'payment_id' => $payment->id], $payment, 'payment', 'error');
            } elseif (in_array($order->status, [OrderStatus::NEW->value, OrderStatus::AWAITING_PAYMENT->value], true)) {
                $order->changeStatus(
                    OrderStatus::ACCEPTED,
                    'Оплата получена (Сбербанк)',
                    null
                );
            } elseif ($order->status !== OrderStatus::CANCELLED->value) {
                // A late bank settlement for an already cancelled order must
                // create a refund review, NOT re-export a cancelled sale to 1C.
                OrderOneCSyncDispatcher::dispatch((int) $order->id);
            }
        } else {
            $gatewayLog->log(self::GATEWAY_ID, 'callback_failed', 'Оплата не прошла: заказ ' . $order->number . ' — ' . ($response->getMessage() ?? 'отклонено'), [
                'order_id' => $order->id,
                'order_number' => $order->number,
                'amount' => (float) $payment->getAmount(),
                'message' => $response->getMessage(),
                'operation' => $payloadClean['operation'] ?? null,
                'contact_email' => $order->contact_email,
                'ip' => $requestIp,
            ], $payment, 'payment', 'warning');
        }
        });
        return true;
    }

    private function resolveOrder(mixed $mdOrder, mixed $orderNumber): ?Order
    {
        $paymentModel = PaymentProxy::modelClass();

        if (!empty($mdOrder)) {
            $payment = $paymentModel::query()
                ->where('remote_id', (string) $mdOrder)
                ->where('payable_type', 'order')
                ->orderByDesc('id')
                ->first();
            if ($payment && $payment->payable_id) {
                $order = Order::find($payment->payable_id);
                if ($order) {
                    return $order;
                }
            }
        }

        if (!empty($orderNumber)) {
            $orderNumber = (string) $orderNumber;
            $order = Order::where('number', $orderNumber)->first();
            if ($order) {
                return $order;
            }

            // Номер попытки Сбера: ORDER-1-S12 → ORDER-1
            if (preg_match('/^(.+)-S\d+$/', $orderNumber, $matches) === 1) {
                return Order::where('number', $matches[1])->first();
            }
        }

        return null;
    }

    public function failed(\Throwable $e): void
    {
        Log::channel('payments')->error('Обработка уведомления Сбера завершилась ошибкой: ' . $e->getMessage(), [
            'payload' => $this->payload,
            'trace' => $e->getTraceAsString(),
        ]);
    }
}
