<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Products\ProductResource;
use App\Livewire\StaffNotificationCenter;
use App\Models\Product\Product;
use App\Models\User;
use App\Services\StaffNotifications\LinksStaffNotificationTarget;
use App\Services\StaffNotifications\StaffNotifications;
use App\Services\StaffNotifications\StaffNotificationTarget;
use Filament\Facades\Filament;
use Illuminate\Notifications\DatabaseNotification;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class StaffNotificationCenterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        config(['staff_notifications.events' => ['center-test.product' => StaffCenterFixtureType::class]]);
    }

    public function test_center_authenticates_direct_read_and_target_actions_by_recipient(): void
    {
        $actor = $this->staff('viewer');
        $colleague = $this->staff('editor');
        $product = Product::factory()->create();
        $mine = $this->createNotification($actor, $product);
        $theirs = $this->createNotification($colleague, $product);

        $this->actingAs($actor, 'web');
        $this->getJson(route('admin.staff-notifications.unread'))
            ->assertOk()->assertExactJson(['count' => 1])->assertHeader('Cache-Control', 'no-store, private');
        $this->actingAs($actor, 'web');

        Livewire::test(StaffNotificationCenter::class)
            ->call('openCenter')->assertSee((string) $mine->id)->assertDontSee((string) $theirs->id)
            ->assertDontSee('Test-only event field');
        Livewire::test(StaffNotificationCenter::class)->call('markRead', $theirs->id)->assertStatus(404);
        Livewire::test(StaffNotificationCenter::class)->call('openTarget', $theirs->id)->assertStatus(404);
        $this->assertNull($theirs->fresh()->read_at);
        Livewire::test(StaffNotificationCenter::class)->call('markRead', $mine->id)->assertSuccessful();
        $this->assertNotNull($mine->fresh()->read_at);
        $this->assertNull($theirs->fresh()->read_at);

        $expected = ProductResource::getUrl('view', ['record' => $product], isAbsolute: false, panel: 'admin_sv');
        Livewire::test(StaffNotificationCenter::class)->call('openTarget', $mine->id)->assertRedirect($expected);
    }

    public function test_object_and_panel_revocation_hide_existing_rows_and_block_direct_actions(): void
    {
        $actor = $this->staff('viewer');
        $allowed = Product::factory()->create();
        $deleted = Product::factory()->create();
        $first = $this->createNotification($actor, $allowed);
        $second = $this->createNotification($actor, $deleted);

        $this->actingAs($actor, 'web');
        $component = Livewire::test(StaffNotificationCenter::class)->call('openCenter');
        $component->assertSee((string) $first->id)->assertSee((string) $second->id);
        $deleted->delete();

        Livewire::test(StaffNotificationCenter::class)->call('openCenter')
            ->assertSee((string) $first->id)->assertDontSee((string) $second->id);
        Livewire::test(StaffNotificationCenter::class)->call('openTarget', $second->id)->assertStatus(404);

        $actor->revokePermissionTo('view products');
        Livewire::test(StaffNotificationCenter::class)->call('openCenter')
            ->assertDontSee((string) $first->id)->assertSee('У вас пока нет служебных уведомлений.');
        Livewire::test(StaffNotificationCenter::class)->call('markRead', $first->id)->assertStatus(404);
        Livewire::test(StaffNotificationCenter::class)->call('openTarget', $first->id)->assertStatus(404);
        Livewire::test(StaffNotificationCenter::class)->call('markAllRead')->assertSuccessful();
        $this->assertNull($first->fresh()->read_at);
        $this->assertNull($second->fresh()->read_at);

        $actor->removeRole('viewer');
        $this->getJson(route('admin.staff-notifications.unread'))->assertForbidden();
        $this->actingAs($actor->fresh(), 'web');
        $component->call('markAllRead')->assertStatus(403);
    }

    private function staff(string $role): User
    {
        Permission::findOrCreate('view products', 'web');
        Permission::findOrCreate('viewAny products', 'web');

        return User::factory()->create()->assignRole(Role::findOrCreate($role, 'web'))
            ->givePermissionTo(['view products', 'viewAny products']);
    }

    private function createNotification(User $user, Product $product): DatabaseNotification
    {
        $service = app(StaffNotifications::class);
        $event = $service->register('center-test.product', $user->id.'-'.$product->id, [
            'recipient' => $user->id,
            'product_id' => $product->id,
        ]);
        $service->processEvent($event->id);

        return $user->notifications()->where('staff_event_id', $event->id)->sole();
    }
}

final class StaffCenterFixtureType implements LinksStaffNotificationTarget
{
    public function code(): string
    {
        return 'center-test.product';
    }

    public function definition(): array
    {
        return ['title' => 'Карточка товара', 'description' => 'Тест доступа', 'category' => 'Товары', 'channels' => []];
    }

    public function payload(array $input): array
    {
        return ['recipient' => (int) $input['recipient'], 'product_id' => (int) $input['product_id'], 'internal' => 'Test-only event field'];
    }

    public function recipients(array $payload): iterable
    {
        return User::query()->whereKey($payload['recipient'])->get();
    }

    public function allows(User $user, array $payload): bool
    {
        return $user->id === $payload['recipient']
            && $user->can('view products')
            && Product::query()->whereKey($payload['product_id'])->exists();
    }

    public function message(array $payload): array
    {
        return ['title' => 'Карточка товара', 'body' => 'Проверьте карточку товара.'];
    }

    public function target(array $payload): ?StaffNotificationTarget
    {
        return new StaffNotificationTarget(ProductResource::class, $payload['product_id'], 'view');
    }
}
