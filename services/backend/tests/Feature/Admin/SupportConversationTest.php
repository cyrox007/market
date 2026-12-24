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
