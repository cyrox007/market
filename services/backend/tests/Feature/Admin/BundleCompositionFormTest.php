<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\RelationManagers\ProductVariantsRelationManager;
use App\Models\Product\Product;
use App\Models\User;
use App\Services\Product\SellableBundle;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BundleCompositionFormTest extends TestCase
{
    public function test_modal_preloads_group_skus_preserves_selection_and_saves_optional_price(): void
    {
        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('super_admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        $root = Product::factory()->create(['is_variable' => true, 'is_sellable_bundle' => true]);
        $group = Product::factory()->create(['is_variable' => true]);
        $sku = Product::factory()->create(['parent_product_id' => $group->id, 'price' => 1500]);
        $other = Product::factory()->create(['parent_product_id' => $group->id, 'price' => 1700]);
        $offer = Product::factory()->create(['parent_product_id' => $root->id]);
        $root->sellableBundleGroups()->attach($group->id);
        app(SellableBundle::class)->saveOfferComposition($offer, [
            ['group_id' => $group->id, 'product_id' => $sku->id, 'quantity' => 1],
        ]);
        $page = Livewire::test(ProductVariantsRelationManager::class, ['ownerRecord' => $root, 'pageClass' => EditProduct::class]);
        $baseline = \Illuminate\Support\Facades\DB::transactionLevel();
        $snapshotSeen = false;
        $fillLevel = null;
        \Illuminate\Support\Facades\DB::listen(function ($query) use ($baseline, $offer, &$snapshotSeen, &$fillLevel): void {
            if (! str_contains($query->sql, 'sellable_bundle_components') || ! in_array((int) $offer->id, array_map('intval', array_filter($query->bindings, 'is_numeric')), true)) {
                return;
            }
            $level = $query->connection->transactionLevel();
            $joined = str_contains(strtolower($query->sql), ' join ');
            if (! $joined && $level > $baseline) {
                $snapshotSeen = true;
            }
            if ($snapshotSeen && $joined && str_contains($query->sql, 'pivot_quantity') && $fillLevel === null) {
                $fillLevel = $level;
            }
        });
        $page->mountTableAction('editKitComposition', $offer)
            ->assertActionDataSet(['sku_'.$group->id => $sku->id, 'qty_'.$group->id => 1, 'bundle_price' => null])
            ->assertFormFieldExists('sku_'.$group->id, fn (Select $field): bool => $field->isPreloaded() && isset($field->getOptions()[$sku->id], $field->getOptions()[$other->id]));
        $this->assertTrue($snapshotSeen);
        $this->assertNotNull($fillLevel);
        $this->assertGreaterThan($baseline, $fillLevel, 'Состав формы прочитан до освобождения блокировок снимка');
        $this->assertSame($baseline, \Illuminate\Support\Facades\DB::transactionLevel());
        $page->setActionData(['sku_'.$group->id => $sku->id, 'qty_'.$group->id => 1, 'bundle_price' => 1300])
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertEquals(1300, $offer->fresh()->bundle_price);
        $this->assertEquals(1300, $offer->fresh()->price);
        $page->mountTableAction('editKitComposition', $offer)
            ->setActionData(['sku_'.$group->id => $sku->id, 'qty_'.$group->id => 1, 'bundle_price' => ''])
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertNull($offer->fresh()->bundle_price);
        $this->assertEquals(1500, $offer->fresh()->price);
    }

    public function test_two_kit_forms_pivot_only_and_price_are_guarded(): void
    {
        config(['activity_audit.enabled' => true]);
        [$root, $group, $sku, $other, $offer] = $this->fixture();
        $options = ['ownerRecord' => $root, 'pageClass' => EditProduct::class];
        $first = Livewire::test(ProductVariantsRelationManager::class, $options)->mountTableAction('editKitComposition', $offer);
        $second = Livewire::test(ProductVariantsRelationManager::class, $options)->mountTableAction('editKitComposition', $offer);
        $first->setActionData(['sku_'.$group->id => $sku->id, 'qty_'.$group->id => 2, 'bundle_price' => 2500])
            ->callMountedAction()->assertHasNoActionErrors();
        // Цена вообще не изменялась. Конфликт должен определяться по pivot количества.
        $second->setActionData(['sku_'.$group->id => $other->id, 'qty_'.$group->id => 3, 'bundle_price' => 3100])
            ->callMountedAction()->assertHasActionErrors(['bundle_price'])
            ->assertActionDataSet(['sku_'.$group->id => $other->id, 'qty_'.$group->id => 3, 'bundle_price' => 3100]);
        $this->assertEquals(2500, $offer->fresh()->bundle_price);
        $this->assertEquals(2500, $offer->fresh()->price);
        $this->assertSame((int) $sku->id, (int) $offer->sellableBundleComponents()->sole()->id);
        $this->assertEquals(2, $offer->sellableBundleComponents()->sole()->pivot->quantity);
        $event = \App\Models\ActivityAuditEvent::query()->where('event_type', 'product.aggregate_updated')->where('subject_id', $offer->id)->sole();
        $this->assertSame(['bundle_components'], $event->details['fields']);

        Livewire::test(ProductVariantsRelationManager::class, $options)->mountTableAction('editKitComposition', $offer->fresh())
            ->setActionData(['sku_'.$group->id => $other->id, 'qty_'.$group->id => 3, 'bundle_price' => 3100])
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertEquals(3100, $offer->fresh()->price);
        $this->assertSame((int) $other->id, (int) $offer->sellableBundleComponents()->sole()->id);
        $this->assertEquals(3, $offer->sellableBundleComponents()->sole()->pivot->quantity);
    }

    public function test_kit_form_rejects_background_group_or_component_price_change(): void
    {
        [$root, $group, $sku, $other, $offer] = $this->fixture();
        $options = ['ownerRecord' => $root, 'pageClass' => EditProduct::class];
        $page = Livewire::test(ProductVariantsRelationManager::class, $options)->mountTableAction('editKitComposition', $offer);
        $page->setActionData(['sku_'.$group->id => $sku->id, 'qty_'.$group->id => 7, 'bundle_price' => 3200]);
        // Штатное сохранение физического SKU запускает перерасчёт цены виртуального предложения.
        $sku->update(['price' => 1900]);
        $page->callMountedAction()->assertHasActionErrors(['bundle_price'])->assertActionDataSet(['qty_'.$group->id => 7, 'bundle_price' => 3200]);
        $this->assertEquals(2500, $offer->fresh()->price);
        $this->assertEquals(1, $offer->sellableBundleComponents()->sole()->pivot->quantity);

        $page = Livewire::test(ProductVariantsRelationManager::class, $options)->mountTableAction('editKitComposition', $offer->fresh());
        $page->setActionData(['sku_'.$group->id => $sku->id, 'qty_'.$group->id => 8, 'bundle_price' => 3300]);
        $anotherGroup = Product::factory()->create();
        Livewire::test(\App\Filament\Resources\Products\RelationManagers\SellableBundleGroupsRelationManager::class, $options)
            ->callTableAction('addGroup', data: ['component_group_id' => $anotherGroup->id])->assertHasNoTableActionErrors();
        $page->callMountedAction()->assertHasActionErrors(['bundle_price'])->assertActionDataSet(['qty_'.$group->id => 8, 'bundle_price' => 3300]);
        $this->assertEquals(2500, $offer->fresh()->bundle_price);
        $this->assertEquals(1, $offer->sellableBundleComponents()->sole()->pivot->quantity);
    }

    public function test_invalid_composition_rolls_back_price_and_keeps_old_mapping(): void
    {
        [$root, $group, $sku, $other, $offer] = $this->fixture();
        $guard = app(\App\Services\Product\ProductAggregateVersion::class);
        $expected = $guard->capture($root, $offer, 'kit');
        try {
            \Illuminate\Support\Facades\DB::transaction(function () use ($root, $offer, $guard, $expected, $group, $sku): void {
                $guard->assertCurrent($root, $offer, $expected, [$sku->id], 'kit');
                $offer->forceFill(['bundle_price' => 9999])->save();
                app(SellableBundle::class)->saveOfferComposition($offer, [['group_id' => $group->id, 'product_id' => $sku->id, 'quantity' => 0]]);
            });
            $this->fail('Некорректный состав должен отклоняться');
        } catch (\Illuminate\Validation\ValidationException $error) {
            $this->assertArrayHasKey('components', $error->errors());
        }
        $this->assertEquals(2500, $offer->fresh()->bundle_price);
        $this->assertEquals(2500, $offer->fresh()->price);
        $this->assertEquals(1, $offer->sellableBundleComponents()->sole()->pivot->quantity);
    }


    public function test_simple_kit_quantity_modal_does_not_overwrite_newer_pivot(): void
    {
        $this->fixture(); // Авторизованный сотрудник, для этого сценария отдельный простой комплект.
        $root = Product::factory()->create(['is_sellable_bundle' => true]);
        $sku = Product::factory()->create();
        $root->sellableBundleComponents()->attach($sku->id, ['quantity' => 1, 'sort_order' => 0]);
        $options = ['ownerRecord' => $root, 'pageClass' => EditProduct::class];
        $component = \App\Filament\Resources\Products\RelationManagers\SellableBundleComponentsRelationManager::class;
        $first = Livewire::test($component, $options)->mountTableAction('editQuantity', $sku);
        $second = Livewire::test($component, $options)->mountTableAction('editQuantity', $sku);
        $first->setActionData(['quantity' => 2, 'sort_order' => 3])->callMountedAction()->assertHasNoActionErrors();
        $second->setActionData(['quantity' => 4, 'sort_order' => 5])->callMountedAction()->assertHasActionErrors(['quantity'])
            ->assertActionDataSet(['quantity' => 4, 'sort_order' => 5]);
        $pivot = $root->sellableBundleComponents()->sole()->pivot;
        $this->assertEquals(2, $pivot->quantity);
        $this->assertEquals(3, $pivot->sort_order);
    }

    private function fixture(): array
    {
        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('super_admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        $root = Product::factory()->create(['is_variable' => true, 'is_sellable_bundle' => true]);
        $group = Product::factory()->create(['is_variable' => true]);
        $sku = Product::factory()->create(['parent_product_id' => $group->id, 'price' => 1500]);
        $other = Product::factory()->create(['parent_product_id' => $group->id, 'price' => 1700]);
        $offer = Product::factory()->create(['parent_product_id' => $root->id, 'bundle_price' => 2500]);
        $root->sellableBundleGroups()->attach($group->id);
        app(SellableBundle::class)->saveOfferComposition($offer, [['group_id' => $group->id, 'product_id' => $sku->id, 'quantity' => 1]]);
        return [$root->fresh(), $group->fresh(), $sku->fresh(), $other->fresh(), $offer->fresh()];
    }
}
