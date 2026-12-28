<?php

use App\Models\Mail\MailEvent;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $title = 'Менеджер ответил на обращение';
        $event = MailEvent::firstOrCreate(['code' => 'support.reply'], ['name' => $title, 'category' => 'transactional', 'is_active' => true]);
        if (! $event->templates()->exists()) {
            $event->templates()->create(['name' => $title, 'subject' => $title,
                'body' => '<p>В переписке с магазином есть новый ответ.</p>', 'variables' => [],
                'is_active' => true, 'is_default' => true]);
        }
    }

    public function down(): void
    {
        // Сохраняем шаблон и правки администратора при откате канала.
    }
};
