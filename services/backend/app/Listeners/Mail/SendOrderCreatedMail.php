<?php

namespace App\Listeners\Mail;

use App\Events\OrderCreated;
use App\Mail\OrderCreatedMail;
use App\Services\Mail\MailEventService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;

/**
 * Слушатель события создания заказа.
 * Отправляет письмо о создании заказа (в очереди, чтобы не блокировать создание заказа).
 */
class SendOrderCreatedMail implements ShouldQueue
{
    public function __construct(
        protected MailEventService $mailEventService
    ) {
    }

    /**
     * Handle the event.
     */
    public function handle(OrderCreated $event): void
    {
        if ($event->customerMailManaged) { return; }
        try {
            $order = $event->getOrder();

            // Проверяем, есть ли email для отправки
            if (!$order->contact_email) {
                Log::warning("SendOrderCreatedMail: No email for order", [
                    'order_id' => $order->id,
                    'order_number' => $order->number,
                ]);
                return;
            }

            // Подготавливаем переменные для шаблона
            $variables = $this->prepareVariables($order);

            // Создаем Mailable
            $mailable = new OrderCreatedMail($order);

            // Отправляем письмо через сервис
            $sent = $this->mailEventService->sendMailable(
                ($order->guest_checkout || $order->user_id === null) ? 'order.created.guest' : 'order.created',
                $order->contact_email,
                $mailable,
                $variables
            );

            if (! $sent) {
                Log::warning('Order creation email was not sent; check mail transport and event settings.', ['order_id' => $order->id]);
                return;
            }

            Log::info("SendOrderCreatedMail: Mail sent for order", [
                'order_id' => $order->id,
                'order_number' => $order->number,
                'email' => $order->contact_email,
            ]);
        } catch (\Exception $e) {
            if ($e instanceof \App\Services\Mail\MailDeliveryException) {
                throw $e;
            }
            Log::error("SendOrderCreatedMail: Error sending mail", [
                'order_id' => $event->getOrder()->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    /**
     * Prepare variables for template.
     *
     * @return array<string, mixed>
     */
    protected function prepareVariables($order): array
    {
        return \App\Services\CustomerNotifications\OrderMailContent::created($order);
    }
}
