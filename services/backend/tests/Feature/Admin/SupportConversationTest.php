<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\SupportConversations\Pages\ViewConversation;
use App\Models\SupportConversation;
use App\Models\User;
use App\Models\StaffNotificationEvent;
use App\Services\StaffNotifications\StaffNotifications;
use App\Services\StaffNotifications\SupportNewEvent;
use App\Services\SupportChat\Conversations;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SupportConversationTest extends TestCase
{
    public function test_manager_sees_contact_type_current_profile_and_review_state(): void
    {
        Http::preventStrayRequests(); Queue::fake();
        $manager = User::factory()->create(); $manager->assignRole(Role::findOrCreate('manager', 'web'));
        $manager->givePermissionTo(['viewAny support_conversations','view support_conversations','update support_conversations','moderate support_conversations']);
        $buyer = User::factory()->create(['name'=>'Тестовый покупатель','email'=>'buyer-profile@example.test']);
        $guest = app(Conversations::class)->start(null,'synthetic-guest','Реклама https://example.test/a https://example.test/b https://example.test/c',(string)Str::uuid(),
            ['first_name'=>'Имя','last_name'=>'Фамилия','patronymic'=>'Отчество','email'=>'guest-profile@example.test']);
        $customer = app(Conversations::class)->start($buyer->id,'synthetic','Когда будет доставка?',(string)Str::uuid());
        $legacy = app(Conversations::class)->start(null,'synthetic-legacy','Прежнее обращение',(string)Str::uuid());
        $this->assertTrue($guest->fresh()->review_required);
        $this->assertSame('new',$guest->fresh()->state);
        $this->assertFalse($customer->fresh()->review_required);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        $this->actingAs($manager,'web');
        Livewire::test(ViewConversation::class,['record'=>$guest->id])->assertSee('Гость')->assertSee('Фамилия Имя Отчество')
            ->assertSee('guest-profile@example.test')->assertSee('не подтверждён')->assertSee('Требуется ручная проверка')->assertSee('В спам')->assertDontSee('buyer-profile@example.test');
        Livewire::test(ViewConversation::class,['record'=>$customer->id])->assertSee('Покупатель')->assertSee('Тестовый покупатель')->assertSee('buyer-profile@example.test')->assertDontSee('guest-profile@example.test');
        Livewire::test(ViewConversation::class,['record'=>$legacy->id])->assertSee('Гость')->assertSee('Имя не указано')->assertSee('Email не указан');
        Livewire::test(\App\Filament\Resources\SupportConversations\Pages\ListConversations::class)
            ->filterTable('customer_type','guest')->assertCanSeeTableRecords([$legacy])->assertCanNotSeeTableRecords([$customer,$guest])
            ->set('activeTab','review')->filterTable('risk_reason','many_links')->assertCanSeeTableRecords([$guest])->assertCanNotSeeTableRecords([$legacy,$customer]);
        Livewire::test(ViewConversation::class,['record'=>$guest->id])->assertSee('Передать менеджеру')->assertSee('На проверке')->call('notSpam')->assertHasNoErrors();
        $this->assertSame('normal',$guest->fresh()->moderation_state);
    }

    public function test_manager_resource_access_staff_event_and_reply(): void
    {
        Http::preventStrayRequests(); Queue::fake();
        $manager = User::factory()->create(); $manager->assignRole(Role::findOrCreate('manager', 'web'));
        $manager->givePermissionTo(['viewAny support_conversations','view support_conversations','update support_conversations','moderate support_conversations']);
        $viewer = User::factory()->create(); $viewer->assignRole(Role::findOrCreate('viewer', 'web'));
        $buyer = User::factory()->create();
        $conversation = app(Conversations::class)->start($buyer->id, 'synthetic', 'Текст обращения', (string) Str::uuid());
        $this->assertFalse(Gate::forUser($viewer)->allows('view', $conversation));
        $event = StaffNotificationEvent::where('type', SupportNewEvent::CODE)->firstOrFail();
        app(StaffNotifications::class)->processEvent($event->id);
        $this->assertSame(1, $manager->notifications()->count());
        $this->assertSame(0, $viewer->notifications()->count());
        $this->assertStringNotContainsString('Текст обращения', json_encode($manager->notifications()->first()->data, JSON_UNESCAPED_UNICODE));
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        $this->actingAs($manager, 'web');
        Livewire::test(ViewConversation::class, ['record' => $conversation->id])->assertSee('Текст обращения')
            ->set('body', 'Добрый день!')->call('reply')->assertHasNoErrors()->assertSee('Добрый день!');
        $this->assertSame(2, SupportConversation::find($conversation->id)->messages()->count());
        $this->assertSame('in_progress', $conversation->fresh()->state);
    }
}
