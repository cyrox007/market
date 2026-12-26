<?php

use App\Models\Mail\MailEvent;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        foreach ([
            'order.paid' => 'Оплата заказа подтверждена',
            'order.cancellation_requested' => 'Заявка на отмену заказа принята',
            'order.cancellation_reviewed' => 'Заявка по заказу рассмотрена',
            'order.refund_confirmed' => 'Возврат по заказу подтверждён',
        ] as $code => $title) {
            $event = MailEvent::firstOrCreate(['code' => $code], ['name' => $title, 'category' => 'transactional', 'is_active' => true]);
            if (! $event->templates()->exists()) {
                $event->templates()->create(['name' => $title, 'subject' => '{{fact_title}} №{{order_number}}',
                    'body' => '<p>{{fact_body}}</p>', 'variables' => ['fact_title', 'fact_body', 'order_number'],
                    'is_active' => true, 'is_default' => true]);
            }
        }
    }

    public function down(): void
    {
        // Сохраняем настроенные шаблоны для безопасного отката канала, как в существующих миграциях MailEvent.
    }
};
