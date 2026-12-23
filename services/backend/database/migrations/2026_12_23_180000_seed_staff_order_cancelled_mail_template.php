<?php

use App\Models\Mail\MailEvent;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $event = MailEvent::firstOrCreate(['code' => 'order.cancelled.manager'], [
            'name' => 'Служебное уведомление об отмене заказа',
            'description' => 'Ссылка на заказ добавляется после проверки прав сотрудника.',
            'category' => 'transactional',
            'is_active' => true,
        ]);

        if (! $event->templates()->exists()) {
            $event->templates()->create([
                'name' => 'Заказ отменён',
                'subject' => 'Заказ №{{order_number}} отменён',
                'body' => '<p>Заказ <strong>№{{order_number}}</strong> отменён.</p>',
                'variables' => ['order_number'],
                'is_active' => true,
                'is_default' => true,
            ]);
        }
    }

    public function down(): void
    {
        // Сохраняем шаблон и правки администратора, как для order.created.manager.
    }
};
