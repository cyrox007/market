<?php

use App\Models\Mail\MailEvent;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Код сохранён для совместимости; получатели определяются ACL N03.
        $staffOrderCreated = MailEvent::firstOrCreate(
            ['code' => 'order.created.manager'],
            [
                'name' => 'Служебное уведомление о новом заказе',
                'description' => 'Ссылка на заказ добавляется сервером после проверки прав.',
                'category' => 'transactional',
                'is_active' => true,
            ]
        );
        if (! $staffOrderCreated->templates()->exists()) {
            $staffOrderCreated->templates()->create([
                'name' => 'Новый заказ для сотрудника',
                'subject' => 'Поступил новый заказ №{{order_number}}',
                'body' => '<p>Интернет-магазин «Светофор мебели»</p><p>Поступил новый заказ <strong>№{{order_number}}</strong>.</p><p>Дата оформления: {{order_date}}</p>',
                'variables' => ['order_number', 'order_date'],
                'is_active' => true,
                'is_default' => true,
            ]);
        }

    }

    public function down(): void
    {
        // Не удалять настройки и шаблоны, изменённые администратором.
    }
};
