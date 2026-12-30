<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\OzonSelectedReviews\Pages\ListOzonSelectedReviews;
use App\Filament\Resources\OzonSelectedReviews\OzonSelectedReviewResource;
use App\Filament\Resources\Reviews\Pages\ListReviews;
use App\Filament\Resources\Reviews\ReviewResource;
use App\Models\Product\OzonSelectedReview;
use App\Models\Product\Product;
use App\Models\User;
use App\Services\Catalog\Transfer\OzonSelectedReviewImport;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class OzonSelectedReviewModerationTest extends TestCase
{
    private function operator(bool $update = true, bool $view = true): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('editor', 'web'));
        if ($view) {
            $user->givePermissionTo(Permission::findOrCreate('viewAny reviews', 'web'));
            $user->givePermissionTo(Permission::findOrCreate('view reviews', 'web'));
        }
        if ($update) {
            $user->givePermissionTo(Permission::findOrCreate('update reviews', 'web'));
        }
        $this->actingAs($user, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));

        return $user;
    }

    private function fixtures(): array
    {
        $product = Product::factory()->create(['sku' => 'MOD-A', 'external_id' => 'MOD-A']);
        $hidden = Product::factory()->create(['sku' => 'MOD-B', 'external_id' => 'MOD-B']);
        $bytes = implode(';', OzonSelectedReviewImport::MINIMIZED_HEADER)."\n"
            ."MOD-A;111;Получен;Синтетический текст;2026-12-01T05:33:01Z;Новый;5\n"
            ."MOD-A;111;Получен;;2026-12-01T05:33:02Z;Новый;5\n"
            ."MOD-A;111;Получен;Невыбранный текст;2026-12-01T05:33:03Z;Новый;5\n"
            ."MOD-B;222;Получен;Недоступный товар;2026-12-01T05:33:04Z;Новый;5\n";
        app(OzonSelectedReviewImport::class)->run($bytes, true);
        $hidden->update(['sold_only_in_bundle' => true]);

        return OzonSelectedReview::orderBy('id')->get()->all();
    }

    public function test_explicit_selected_batch_requires_shared_basis_and_confirmation_and_withdraw_works(): void
    {
        $this->operator();
        [$a, $b, $other, $hidden] = $this->fixtures();
        Livewire::test(ListOzonSelectedReviews::class)
            ->callTableBulkAction('approve_selected', [$a, $b], data: ['rights_reference' => '', 'confirmed' => true])
            ->assertHasActionErrors(['rights_reference']);
        Livewire::test(ListOzonSelectedReviews::class)
            ->callTableBulkAction('approve_selected', [$a, $b], data: ['rights_reference' => 'Synthetic public rights basis', 'confirmed' => false])
            ->assertHasActionErrors(['confirmed']);
        $this->assertDatabaseCount('ozon_selected_reviews', 4);
        $this->assertNull($a->fresh()->approved_at);
        Livewire::test(ListOzonSelectedReviews::class)
            ->callTableBulkAction('approve_selected', [$a, $hidden], data: ['rights_reference' => 'Synthetic shared basis', 'confirmed' => true]);
        $this->assertNull($a->fresh()->approved_at);
        $this->assertNull($hidden->fresh()->approved_at);
        Livewire::test(ListOzonSelectedReviews::class)
            ->callTableBulkAction('approve_selected', [$a, $b], data: ['rights_reference' => 'Synthetic common rights evidence', 'confirmed' => true])
            ->assertHasNoTableBulkActionErrors();
        $this->assertNotNull($a->fresh()->approved_at);
        $this->assertSame('Synthetic common rights evidence', $b->fresh()->rights_reference);
        $this->assertNull($other->fresh()->approved_at);
        $this->assertNull($hidden->fresh()->approved_at);
        Livewire::test(ListOzonSelectedReviews::class)->callTableAction('withdraw', $a->fresh())->assertHasNoActionErrors();
        $this->assertNull($a->fresh()->approved_at);
        $this->assertNull($a->fresh()->rights_reference);
        $this->assertNotNull($b->fresh()->approved_at);
    }

    public function test_imported_reviews_are_reached_from_the_existing_reviews_menu_with_permissions(): void
    {
        $user = $this->operator(update: false);
        $this->assertTrue(ReviewResource::shouldRegisterNavigation());
        $this->assertFalse(OzonSelectedReviewResource::shouldRegisterNavigation());
        Livewire::test(ListReviews::class)->assertActionVisible('importedReviews');
        Livewire::test(ListOzonSelectedReviews::class)->assertActionVisible('storeReviews');
        $user->revokePermissionTo('view reviews');
        $this->actingAs($user->fresh(), 'web');
        Livewire::test(ListReviews::class)->assertActionHidden('importedReviews');
        Livewire::test(ListOzonSelectedReviews::class)->assertForbidden();
    }

    public function test_viewer_cannot_publish_or_open_without_review_permissions(): void
    {
        $viewer = $this->operator(update: false);
        [$one] = $this->fixtures();
        $this->assertFalse(Gate::forUser($viewer)->allows('update', $one));
        Livewire::test(ListOzonSelectedReviews::class)->assertTableBulkActionHidden('approve_selected');
        $this->assertNull($one->fresh()->approved_at);
        $this->operator(update: false, view: false);
        Livewire::test(ListOzonSelectedReviews::class)->assertForbidden();
    }
}
