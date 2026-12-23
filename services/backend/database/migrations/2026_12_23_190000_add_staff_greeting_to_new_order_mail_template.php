<?php

use App\Models\Mail\MailEvent;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $template = MailEvent::findByCode('order.created.manager')?->getActiveTemplate();
        if (! $template || str_contains($template->body, '{{staff_greeting}}') || str_contains($template->body, '{{staff_name}}')) {
            return;
        }

        $template->update([
            'body' => '<p>{{staff_greeting}}</p>'.$template->body,
            'variables' => array_values(array_unique([...($template->variables ?? []), 'staff_greeting'])),
        ]);
    }

    public function down(): void
    {
        // Keep administrator edits to the template on rollback.
    }
};
