<?php

use App\Models\Mail\MailEvent;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_conversations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('guest_digest', 64)->nullable()->index();
            $table->string('creation_key', 64)->unique();
            $table->string('state', 20)->default('new');
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('customer_read_id')->default(0);
            $table->unsignedBigInteger('manager_read_id')->default(0);
            $table->unsignedBigInteger('last_customer_id')->default(0);
            $table->unsignedBigInteger('last_manager_id')->default(0);
            $table->boolean('review_required')->default(false);
            $table->string('previous_state', 20)->nullable();
            $table->timestamp('spam_at')->nullable();
            $table->timestamp('purged_at')->nullable();
            // Required UTC dates are supplied by the application; DATETIME avoids
            // legacy MySQL 5.7 implicit TIMESTAMP defaults and ON UPDATE behavior.
            $table->dateTime('last_message_at');
            $table->timestamps();
            $table->index(['owner_id', 'id']);
            $table->index(['state', 'last_message_at', 'id']);
        });
        Schema::create('support_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('conversation_id')->constrained('support_conversations')->cascadeOnDelete();
            $table->string('author', 12);
            $table->foreignId('sender_id')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('nonce');
            $table->text('body');
            $table->unsignedSmallInteger('risk_score')->default(0);
            $table->json('risk_reasons')->nullable();
            $table->json('features')->nullable();
            $table->timestamps();
            $table->unique(['conversation_id', 'nonce']);
            $table->index(['conversation_id', 'id']);
        });
        Schema::create('support_training_samples', function (Blueprint $table): void {
            $table->foreignId('conversation_id')->primary()->constrained('support_conversations')->cascadeOnDelete();
            $table->boolean('spam');
            $table->json('features');
            $table->unsignedBigInteger('version')->default(1);
            $table->dateTime('trained_at');
            $table->timestamps();
        });
        Schema::create('support_classifier_state', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->json('statistics');
            $table->unsignedBigInteger('version')->default(0);
            $table->timestamps();
        });
        Schema::create('support_moderation_actions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('conversation_id')->constrained('support_conversations')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 24);
            $table->unsignedBigInteger('label_version');
            $table->timestamps();
        });
        Schema::table('customer_notification_events', function (Blueprint $table): void {
            $table->foreignId('support_conversation_id')->nullable()->constrained('support_conversations')->cascadeOnDelete();
        });
        $permissions = ['viewAny support_conversations', 'view support_conversations', 'update support_conversations', 'moderate support_conversations'];
        foreach ($permissions as $permission) {
            $record = Permission::findOrCreate($permission, 'web');
            // Существующие роли не пересоздаём и их прочие права не меняем.
            foreach (Role::whereIn('name', ['admin', 'manager', 'super_admin'])->where('guard_name', 'web')->get() as $role) { $role->givePermissionTo($record); }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['support.new.manager' => 'Новое обращение покупателя', 'support.message.manager' => 'Новое сообщение покупателя'] as $code => $title) {
            $event = MailEvent::firstOrCreate(['code' => $code], ['name' => $title, 'category' => 'transactional', 'is_active' => true]);
            if (! $event->templates()->exists()) {
                $event->templates()->create(['name' => $title, 'subject' => $title,
                    'body' => '<p>{{staff_greeting}}</p><p>'.$title.'. Откройте рабочее место для ответа.</p>',
                    'variables' => ['staff_greeting'], 'is_active' => true, 'is_default' => true]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('customer_notification_events', function (Blueprint $table): void { $table->dropConstrainedForeignId('support_conversation_id'); });
        Schema::dropIfExists('support_moderation_actions');
        Schema::dropIfExists('support_classifier_state');
        Schema::dropIfExists('support_training_samples');
        Schema::dropIfExists('support_messages');
        Schema::dropIfExists('support_conversations');
        Permission::whereIn('name', ['viewAny support_conversations', 'view support_conversations', 'update support_conversations', 'moderate support_conversations'])->where('guard_name', 'web')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        // Почтовые шаблоны с правками менеджера сохраняются при откате, как прежние служебные шаблоны.
    }
};
