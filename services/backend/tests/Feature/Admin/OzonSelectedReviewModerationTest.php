<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Reviews\Pages\ListReviews;
use App\Filament\Resources\Reviews\ReviewResource;
use App\Filament\Resources\Reviews\Tables\ReviewListEntry;
use App\Models\Product\Review;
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
        Livewire::test(ListReviews::class)
            ->callTableBulkAction('approve_selected', [$this->row($a), $this->row($b)], data: ['rights_reference' => '', 'confirmed' => true])
            ->assertHasActionErrors(['rights_reference']);
        Livewire::test(ListReviews::class)
            ->callTableBulkAction('approve_selected', [$this->row($a), $this->row($b)], data: ['rights_reference' => 'Synthetic public rights basis', 'confirmed' => false])
            ->assertHasActionErrors(['confirmed']);
        $this->assertDatabaseCount('ozon_selected_reviews', 4);
        $this->assertNull($a->fresh()->approved_at);
        Livewire::test(ListReviews::class)
            ->callTableBulkAction('approve_selected', [$this->row($a), $this->row($hidden)], data: ['rights_reference' => 'Synthetic shared basis', 'confirmed' => true]);
        $this->assertNull($a->fresh()->approved_at);
        $this->assertNull($hidden->fresh()->approved_at);
        Livewire::test(ListReviews::class)
            ->callTableBulkAction('approve_selected', [$this->row($a), $this->row($b)], data: ['rights_reference' => 'Synthetic common rights evidence', 'confirmed' => true])
            ->assertHasNoTableBulkActionErrors();
        $this->assertNotNull($a->fresh()->approved_at);
        $this->assertSame('Synthetic common rights evidence', $b->fresh()->rights_reference);
        $this->assertNull($other->fresh()->approved_at);
        $this->assertNull($hidden->fresh()->approved_at);
        Livewire::test(ListReviews::class)->callTableAction('withdraw', (string) $this->row($a)->getKey())->assertHasNoActionErrors();
        $this->assertNull($a->fresh()->approved_at);
        $this->assertNull($a->fresh()->rights_reference);
        $this->assertNotNull($b->fresh()->approved_at);
    }

    private function row(Review|OzonSelectedReview $review): ReviewListEntry
    {
        return ReviewListEntry::listing()
            ->where('source', $review instanceof Review ? 'site' : 'ozon')
            ->where('original_id', $review->id)->firstOrFail();
    }

    public function test_one_list_filters_both_sources_and_preserves_distinct_ids_and_permissions(): void
    {
        $user = $this->operator();
        [$a, $b, $other, $hidden] = $this->fixtures();
        $native = Review::factory()->create(['id' => $a->id, 'product_id' => $a->product_id, 'comment' => 'Native synthetic comment', 'is_approved' => false]);
        $nativeRow = $this->row($native);
        $ozonRow = $this->row($a);
        $this->assertNotSame($nativeRow->getKey(), $ozonRow->getKey());
        $this->assertTrue(ReviewResource::shouldRegisterNavigation());

        Livewire::test(ListReviews::class)
            ->assertCanSeeTableRecords([$nativeRow, $ozonRow])
            ->assertDontSee('Импортированные отзывы')
            ->filterTable('source', 'site')
            ->assertCanSeeTableRecords([$nativeRow])
            ->assertCanNotSeeTableRecords([$ozonRow])
            ->filterTable('source', 'ozon')
            ->assertCanSeeTableRecords([$ozonRow])
            ->assertCanNotSeeTableRecords([$nativeRow])
            ->filterTable('has_text', '0')
            ->assertCanSeeTableRecords([$this->row($b)])
            ->assertCanNotSeeTableRecords([$ozonRow]);

        // Filament receives a string key from the browser even when the
        // physical models use numeric IDs. Test actual record resolution,
        // including malformed and nonexistent keys, before mounting actions.
        $component = Livewire::test(ListReviews::class)->instance();
        $this->assertSame('site', $component->getTableRecord((string) $nativeRow->getKey())?->source);
        $this->assertSame((int) $native->id, (int) $component->getTableRecord((string) $nativeRow->getKey())?->original_id);
        $this->assertSame('ozon', $component->getTableRecord((string) $ozonRow->getKey())?->source);
        $this->assertSame((int) $a->id, (int) $component->getTableRecord((string) $ozonRow->getKey())?->original_id);
        $this->assertNull($component->getTableRecord($nativeRow->getKey().'x'));
        $this->assertNull($component->getTableRecord('999999999'));
        Livewire::test(ListReviews::class)->assertTableActionHidden('approve', '999999999');
        Livewire::test(ListReviews::class)->assertTableActionHidden('approve', (string) $ozonRow->getKey());

        // Each action resolves the original record; overlapping source IDs and
        // mixed selections cannot approve, modify or delete the wrong record.
        Livewire::test(ListReviews::class)->callTableBulkAction('approve', [$nativeRow, $ozonRow]);
        Livewire::test(ListReviews::class)->callTableBulkAction('approve_selected', [$nativeRow, $ozonRow],
            data: ['rights_reference' => 'Synthetic evidence', 'confirmed' => true]);
        $this->assertFalse($native->fresh()->is_approved);
        $this->assertNull($a->fresh()->approved_at);
        Livewire::test(ListReviews::class)->callTableAction('approve', (string) $nativeRow->getKey())->assertHasNoActionErrors();
        $this->assertTrue($native->fresh()->is_approved);
        $this->assertNull($a->fresh()->approved_at);
        Livewire::test(ListReviews::class)
            ->filterTable('is_approved', '1')
            ->assertCanSeeTableRecords([$this->row($native)])
            ->assertCanNotSeeTableRecords([$ozonRow])
            ->filterTable('is_approved', '0')
            ->assertCanSeeTableRecords([$ozonRow])
            ->assertCanNotSeeTableRecords([$this->row($native)]);
        Livewire::test(ListReviews::class)->callTableAction('reject', $this->row($native))->assertHasNoActionErrors();
        $this->assertFalse($native->fresh()->is_approved);

        $user->revokePermissionTo('view reviews');
        $this->actingAs($user->fresh(), 'web');
        Livewire::test(ListReviews::class)
            ->assertCanSeeTableRecords([$nativeRow])
            ->assertCanNotSeeTableRecords([$ozonRow])
            ->assertTableBulkActionHidden('approve_selected')
            ->assertTableActionHidden('withdraw', (string) $ozonRow->getKey())
            ->filterTable('source', 'ozon')
            ->assertCanNotSeeTableRecords([$ozonRow, $nativeRow]);
    }

    public function test_viewer_cannot_publish_or_open_without_review_permissions(): void
    {
        $viewer = $this->operator(update: false);
        [$one] = $this->fixtures();
        $this->assertFalse(Gate::forUser($viewer)->allows('update', $one));
        Livewire::test(ListReviews::class)->assertTableBulkActionHidden('approve_selected')->assertCanSeeTableRecords([$this->row($one)]);
        $this->assertNull($one->fresh()->approved_at);
        $this->operator(update: false, view: false);
        Livewire::test(ListReviews::class)->assertForbidden();
    }
}
