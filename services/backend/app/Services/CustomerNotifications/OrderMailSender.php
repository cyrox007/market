<?php

namespace App\Services\CustomerNotifications;

use App\Mail\OrderCancelledMail;
use App\Mail\OrderCreatedMail;
use App\Mail\OrderFactMail;
use App\Mail\OrderStatusChangedMail;
use App\Models\CustomerNotificationEvent;
use App\Models\Mail\MailEvent;
use App\Models\Order\Order;
use App\Models\User;
use App\Services\Mail\MailDeliveryPolicy;

final class OrderMailSender implements CustomerMailSender
{
    public function prepare(CustomerNotificationEvent $event, Order $order): ?object
    {
        if (! $this->applicable($event, $order)) { return null; }
        $mailer = (string) config('mail.default');
        $transport = config('mail.mailers.'.$mailer.'.transport');
        // Никакого log/failover/roundrobin: исключить запись секретов и неявную повторную передачу.
        if (! in_array($transport, ['smtp', 'sendmail'], true) && ! (app()->environment('testing') && $transport === 'array')) {
            throw new \RuntimeException('Для покупательских доставок требуется прямой почтовый транспорт.');
        }
        [$code, $mailable, $variables] = match ($event->type) {
            'order.created' => [($order->guest_checkout || $order->user_id === null) ? 'order.created.guest' : 'order.created',
                new OrderCreatedMail($order), OrderMailContent::created($order)],
            'order.cancelled' => ['order.cancelled', new OrderCancelledMail($order), OrderMailContent::cancelled($order)],
            'order.paid', 'order.cancellation_requested', 'order.cancellation_reviewed', 'order.refund_confirmed' => [
                $event->type, new OrderFactMail($order, $event->title, $event->body),
                ['fact_title' => $event->title, 'fact_body' => $event->body, 'order_number' => $order->number],
            ],
            default => ['order.status_changed', new OrderStatusChangedMail($order, $event->old_status, $event->new_status),
                OrderMailContent::transition($order, $event->old_status, $event->new_status)],
        };
        if (! app(MailDeliveryPolicy::class)->deliver($code, $order->contact_email, fn () => true)) { return null; }
        $template = MailEvent::findByCode($code)?->getActiveTemplate();
        if (! $template || ! $template->is_active) { throw new \RuntimeException('Шаблон покупательского письма недоступен.'); }
        $rendered = $template->replaceVariables($variables, html: true);
        $mailable->subject($rendered['subject']);
        $mailable->setBody($rendered['body']);
        return new PreparedMail($event->id, $code, $order->contact_email, $mailer, $mailable);
    }

    public function send(object $prepared): void
    {
        if (! $prepared instanceof PreparedMail) { throw new \LogicException('Неверный тип подготовленного письма.'); }
        $event = CustomerNotificationEvent::query()->with('order')->find($prepared->eventId);
        $order = $event?->order;
        if (! $event || ! $order || ! $this->applicable($event, $order) || $order->contact_email !== $prepared->recipient
            || ! app(MailDeliveryPolicy::class)->deliver($prepared->code, $prepared->recipient, fn () => true)) {
            throw new SuppressedMail('Получатель или применимость изменились.');
        }
        // Отдельный экземпляр штатного MailManager: не менять транспорт прежних сообщений.
        $manager = clone app('mail.manager');
        $manager->forgetMailers();
        $mailer = $manager->mailer($prepared->mailer);
        $transport = new CustomerMailTransport($mailer->getSymfonyTransport(), $prepared->recipient);
        $mailer->setSymfonyTransport($transport);
        // Любое исключение после начала send считаем неопределённым. Не логируем тело/адрес/trace.
        try {
            if ($mailer->to($prepared->recipient)->send($prepared->mailable) === null) {
                throw new SuppressedMail('Отправка была отменена.');
            }
        } catch (\Throwable $failure) {
            if (! $transport->accepted()) { throw $failure; }
            // Сбой listener после принятия SMTP не является поводом повторить письмо.
        }
    }

    private function applicable(CustomerNotificationEvent $event, Order $order): bool
    {
        if ($event->owner_id !== $order->user_id || ! $order->contact_email) { return false; }
        if ($event->type === 'order.created') { return true; }
        if ($event->type === 'order.cancelled') { return $order->status === 'cancelled'; }
        if ($order->user_id && User::whereKey($order->user_id)->where('email_order_notifications', false)->exists()) { return false; }
        if (in_array($event->type, ['order.paid', 'order.refund_confirmed'], true)) { return true; }
        if ($event->type === 'order.cancellation_requested') {
            return ! in_array($order->status, ['cancelled', 'delivered'], true)
                && $order->cancellationRequest()->whereIn('status', ['new', 'review'])->exists();
        }
        if ($event->type === 'order.cancellation_reviewed') {
            return $order->status !== 'cancelled' && $order->cancellationRequest()->where('status', 'resolved')->exists();
        }
        if ($event->type === 'order.preparing') { return in_array($order->status, ['accepted', 'assembling'], true); }
        return $event->new_status === $order->status;
    }
}
