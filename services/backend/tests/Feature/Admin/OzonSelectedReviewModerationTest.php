<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ViewProduct;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\Products\RelationManagers\ProductReviewsRelationManager;
use App\Filament\Resources\Reviews\Pages\ListReviews;
use App\Filament\Resources\Reviews\ReviewResource;
use App\Filament\Resources\Reviews\Tables\ReviewListEntry;
use App\Models\Product\Review;
use App\Models\Product\OzonSelectedReview;
use App\Models\Product\Product;
use App\Models\User;
use App\Services\Catalog\Transfer\OzonSelectedReviewImport;
use App\Services\Catalog\Transfer\OzonSelectedReviewModeration;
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

    private function productOperator(bool $update = true, bool $viewProduct = true): User
    {
        $user = $this->operator(update: $update);
        if ($viewProduct) {
            $user->givePermissionTo(Permission::findOrCreate('viewAny products', 'web'));
            $user->givePermissionTo(Permission::findOrCreate('view products', 'web'));
        }
        $this->actingAs($user->fresh(), 'web');

        return $user;
    }

    private function product(string $code, array $fields = []): Product
    {
        return Product::factory()->create(['sku' => $code, 'external_id' => $code, ...$fields]);
    }

    private function importedFor(Product $product, string $text, bool $publish = false): OzonSelectedReview
    {
        $bytes = implode(';', OzonSelectedReviewImport::MINIMIZED_HEADER)."\n"
            .$product->external_id.';'.(100000 + $product->id).';Получен;'.$text.";2026-12-01T05:33:01Z;Новый;5\n";
        app(OzonSelectedReviewImport::class)->run($bytes, true);
        $row = OzonSelectedReview::where('product_id', $product->id)->sole();
        if ($publish) {
            app(OzonSelectedReviewModeration::class)->approve([$row->id], 'Synthetic rights basis');
        }

        return $row;
    }

    private function productTab(Product $product, string $page = ViewProduct::class)
    {
        return Livewire::test(ProductReviewsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => $page]);
    }

    public function test_actual_product_view_reviews_tab_shows_native_imported_mixed_and_empty_records(): void
    {
        $this->withoutVite();
        $operator = $this->productOperator();
        $nativeOnly = $this->product('TAB-NATIVE');
        $importOnly = $this->product('TAB-IMPORTED');
        $mixed = $this->product('TAB-MIXED');
        $empty = $this->product('TAB-EMPTY');
        $outside = $this->product('TAB-OUTSIDE');

        $import = $this->importedFor($importOnly, 'Импортированная синтетическая оценка', true);
        $mixedImport = $this->importedFor($mixed, 'Смешанная синтетическая оценка');
        // Same physical primary key in the two different source tables.
        $mixedNative = Review::factory()->create([
            'id' => $mixedImport->id, 'product_id' => $mixed->id, 'comment' => 'Смешанный собственный отзыв', 'is_approved' => false,
        ]);
        $native = Review::factory()->create(['product_id' => $nativeOnly->id, 'comment' => 'Только собственный отзыв']);
        $outsideImport = $this->importedFor($outside, 'Чужая синтетическая оценка', true);
        $outsideNative = Review::factory()->create(['product_id' => $outside->id, 'comment' => 'Чужой собственный отзыв']);

        // Exact actual route and tab (the already-existing resource relation
        // index), not just standalone query or global reviews navigation.
        $url = ProductResource::getUrl('view', ['record' => $importOnly, 'relation' => '2'], isAbsolute: false, panel: 'admin_sv');
        $this->get($url)->assertOk()
            ->assertSee('Импортированная синтетическая оценка')->assertSee('Ozon')
            ->assertDontSee('Чужая синтетическая оценка')->assertDontSee('Чужой собственный отзыв');

        $this->actingAs($operator->fresh(), 'web');
        $this->productTab($importOnly)
            ->assertCanSeeTableRecords([$this->row($import)])
            ->assertCanNotSeeTableRecords([$this->row($native), $this->row($outsideImport), $this->row($outsideNative)])
            ->assertDontSee('Нет отзывов')
            ->assertSee('Ozon')
            ->filterTable('source', 'site')->assertCanNotSeeTableRecords([$this->row($import)])
            ->filterTable('source', 'ozon')->assertCanSeeTableRecords([$this->row($import)]);
        $this->productTab($nativeOnly)
            ->assertCanSeeTableRecords([$this->row($native)])
            ->assertCanNotSeeTableRecords([$this->row($import), $this->row($mixedImport)])
            ->assertDontSee('Нет отзывов');
        $this->productTab($empty)->assertSee('Нет отзывов')
            ->assertCanNotSeeTableRecords([$this->row($native), $this->row($import)]);
        $nativeRow = $this->row($mixedNative);
        $importRow = $this->row($mixedImport);
        $this->assertNotSame($nativeRow->getKey(), $importRow->getKey());
        $tab = $this->productTab($mixed)->assertCanSeeTableRecords([$nativeRow, $importRow])
            ->assertCanNotSeeTableRecords([$this->row($outsideNative), $this->row($outsideImport)]);
        $this->assertSame('site', $tab->instance()->getTableRecord((string) $nativeRow->getKey())?->source);
        $this->assertSame('ozon', $tab->instance()->getTableRecord((string) $importRow->getKey())?->source);
        $this->assertNull($tab->instance()->getTableRecord((string) $this->row($outsideImport)->getKey()));
        $this->assertNull($tab->instance()->getTableRecord((string) $this->row($outsideNative)->getKey()));
        $this->assertNull($tab->instance()->getTableRecord($nativeRow->getKey().'x'));

        // Global list still uses the same unscoped projection.
        Livewire::test(ListReviews::class)->assertCanSeeTableRecords([$nativeRow, $importRow, $this->row($outsideImport)]);
    }

    public function test_product_tab_reuses_source_aware_moderation_and_never_mutates_another_product(): void
    {
        $this->productOperator();
        $owner = $this->product('TAB-MODERATE');
        $other = $this->product('TAB-OTHER');
        $import = $this->importedFor($owner, 'Оценка на модерации');
        $otherImport = $this->importedFor($other, 'Чужая оценка на модерации');
        $native = Review::factory()->create(['id' => $import->id, 'product_id' => $owner->id, 'is_approved' => false]);
        $otherNative = Review::factory()->create(['product_id' => $other->id, 'is_approved' => false]);
        $nativeRow = $this->row($native);
        $importRow = $this->row($import);
        $foreignRow = $this->row($otherImport);
        $foreignNative = $this->row($otherNative);

        $this->productTab($owner)
            ->assertTableActionHidden('approve', (string) $importRow->getKey())
            ->assertTableActionHidden('edit_native', (string) $importRow->getKey())
            ->assertTableActionHidden('delete_native', (string) $importRow->getKey())
            ->assertTableActionHidden('approve', (string) $foreignNative->getKey());

        // The scoped table query also filters a forged bulk selection of
        // physical IDs from another product before any shared action runs.
        $this->productTab($owner)->call('mountAction', 'approve', [], ['table' => true, 'recordKey' => (string) $foreignNative->getKey()])
            ->assertSet('mountedActions', []);
        $this->productTab($owner)->callTableBulkAction('approve', [$foreignNative]);
        $this->productTab($owner)->callTableBulkAction('approve_selected', [$foreignRow],
            data: ['rights_reference' => 'Synthetic rights', 'confirmed' => true]);
        $this->assertFalse($otherNative->fresh()->is_approved);
        $this->assertNull($otherImport->fresh()->approved_at);

        $this->productTab($owner)->callTableBulkAction('approve_selected', [$nativeRow, $importRow],
            data: ['rights_reference' => 'Synthetic rights', 'confirmed' => true]);
        $this->assertNull($import->fresh()->approved_at);
        $this->assertFalse($native->fresh()->is_approved);
        $this->productTab($owner)->callTableAction('approve', (string) $nativeRow->getKey())->assertHasNoActionErrors();
        $this->assertTrue($native->fresh()->is_approved);
        $this->assertNull($import->fresh()->approved_at);
        $this->productTab($owner)->callTableBulkAction('approve_selected', [$importRow], data: ['rights_reference' => '', 'confirmed' => true])
            ->assertHasActionErrors(['rights_reference']);
        $this->productTab($owner)->callTableBulkAction('approve_selected', [$importRow], data: ['rights_reference' => 'Synthetic rights', 'confirmed' => false])
            ->assertHasActionErrors(['confirmed']);
        $this->productTab($owner)->callTableBulkAction('approve_selected', [$importRow], data: ['rights_reference' => 'Synthetic rights', 'confirmed' => true])
            ->assertHasNoTableBulkActionErrors();
        $this->assertNotNull($import->fresh()->approved_at);
        $this->assertTrue($native->fresh()->is_approved);
        $this->productTab($owner)->callTableAction('withdraw', (string) $importRow->getKey())->assertHasNoActionErrors();
        $this->assertNull($import->fresh()->approved_at);
        $this->assertTrue($native->fresh()->is_approved);
        $this->assertNull($otherImport->fresh()->approved_at);
        $this->assertFalse($otherNative->fresh()->is_approved);
    }

    public function test_variant_tab_inherits_only_native_parent_reviews_and_preserves_review_rights(): void
    {
        $user = $this->productOperator(update: false);
        $parent = $this->product('TAB-PARENT', ['is_variable' => true]);
        $a = $this->product('TAB-A', ['parent_product_id' => $parent->id]);
        $b = $this->product('TAB-B', ['parent_product_id' => $parent->id]);
        $native = Review::factory()->create(['product_id' => $parent->id]);
        $aImported = $this->importedFor($a, 'Оценка предложения А', true);
        $bImported = $this->importedFor($b, 'Оценка предложения Б', true);
        $this->productTab($a)->assertCanSeeTableRecords([$this->row($native), $this->row($aImported)])
            ->assertCanNotSeeTableRecords([$this->row($bImported)])
            ->assertTableBulkActionHidden('approve_selected')
            ->assertTableActionHidden('withdraw', $this->row($aImported));
        $this->productTab($b)->assertCanSeeTableRecords([$this->row($native), $this->row($bImported)])
            ->assertCanNotSeeTableRecords([$this->row($aImported)]);
        $this->productTab($parent)->assertCanSeeTableRecords([$this->row($native)])
            ->assertCanNotSeeTableRecords([$this->row($aImported), $this->row($bImported)]);

        $aRow = $this->row($aImported);
        $user->revokePermissionTo('view reviews');
        $this->actingAs($user->fresh(), 'web');
        $this->productTab($a)->assertCanSeeTableRecords([$this->row($native)])
            ->assertCanNotSeeTableRecords([$aRow])->assertTableBulkActionHidden('approve_selected');
        $user->revokePermissionTo('viewAny reviews');
        $this->actingAs($user->fresh(), 'web');
        $this->productTab($a)->assertForbidden();
        $user->givePermissionTo(Permission::findOrCreate('viewAny reviews', 'web'));
        $user->revokePermissionTo('view products');
        $this->actingAs($user->fresh(), 'web');
        $this->productTab($a)->assertForbidden();
        $this->assertFalse(ProductReviewsRelationManager::canViewForRecord($a, ViewProduct::class));
    }

    public function test_native_review_creation_in_edit_tab_uses_parent_and_never_creates_imported_record(): void
    {
        $user = $this->productOperator(update: false);
        $user->givePermissionTo(Permission::findOrCreate('create reviews', 'web'));
        $this->actingAs($user->fresh(), 'web');
        $parent = $this->product('TAB-CREATE-PARENT', ['is_variable' => true]);
        $offer = $this->product('TAB-CREATE-OFFER', ['parent_product_id' => $parent->id]);
        $this->productTab($offer, EditProduct::class)
            ->callTableAction('create_native', data: [
                'name' => 'Синтетический автор', 'rating' => '3', 'comment' => 'Синтетический собственный отзыв',
                'is_approved' => false,
            ])->assertHasNoActionErrors();
        $this->assertDatabaseHas('reviews', ['product_id' => $parent->id, 'rating' => 3, 'is_approved' => false]);
        $this->assertDatabaseMissing('reviews', ['product_id' => $offer->id]);
        $this->assertDatabaseCount('ozon_selected_reviews', 0);
    }

}
