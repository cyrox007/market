<?php

use App\Models\Mail\MailEvent;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $event = MailEvent::firstOrCreate(['code' => 'order.cancellation_requested.manager'], [
            'name' => 'Служебное уведомление о заявке на отмену',
            'description' => 'Ссылка на заказ добавляется после проверки прав сотрудника.',
            'category' => 'transactional',
            'is_active' => true,
        ]);

        if (! $event->templates()->exists()) {
            $event->templates()->create([
                'name' => 'Новая заявка на отмену заказа',
                'subject' => 'Заявка на отмену заказа №{{order_number}}',
                'body' => '<p>{{staff_greeting}}</p><p>Покупатель просит отменить заказ <strong>№{{order_number}}</strong>. Причина указана в карточке заказа.</p>',
                'variables' => ['staff_greeting', 'order_number'],
                'is_active' => true,
                'is_default' => true,
            ]);
        }
    }

    public function down(): void
    {
        // Сохраняем шаблон и правки администратора при откате.
    }
};
