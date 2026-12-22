<?php

namespace Tests\Feature\Admin;

use App\Actions\Product\Data\MergeProductsIntoVariableProductData;
use App\Actions\Product\MergeProductsIntoVariableProductAction;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\RelationManagers\ProductVariantsRelationManager;
use App\Models\Product\Attribute;
use App\Models\Product\Product;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Связка «форма админки → действие» для объединения, отвязки и привязки вариантов.
 */
class ProductVariantGroupAdminActionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Attribute::ensureVariantAttribute();

        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('super_admin');
        $this->actingAs($user);

        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
    }

    public function test_merge_bulk_action_passes_form_name_and_labels_to_merge(): void
    {
        $white = Product::factory()->create(['name' => '085.001.206 Стенка МАРТА-11 Белый гладкий']);
        $oak = Product::factory()->create(['name' => '085.001.205 Стенка МАРТА-11 Венге/Лоредо']);

        Livewire::test(ListProducts::class)
            ->callTableBulkAction('merge_into_variable', [$white, $oak], data: [
                'parent_name' => 'Стенка «Марта»',
                'variants' => [
                    ['product_id' => $white->id, 'variant_label' => 'Белый'],
                    ['product_id' => $oak->id, 'variant_label' => 'Венге'],
                ],
            ])
            ->assertHasNoTableBulkActionErrors();

        $parent = Product::query()->where('name', 'Стенка «Марта»')->first();
        $this->assertNotNull($parent);
        $this->assertSame($parent->id, $white->fresh()->parent_product_id);
        $this->assertSame($parent->id, $oak->fresh()->parent_product_id);
        $this->assertDatabaseHas('product_product_attributes', ['product_id' => $white->id, 'custom_value' => 'Белый']);
        $this->assertDatabaseHas('product_product_attributes', ['product_id' => $oak->id, 'custom_value' => 'Венге']);
    }

    public function test_merge_bulk_action_prefills_auto_name_and_labels(): void
    {
        $white = Product::factory()->create(['name' => '085.001.206 Стенка МАРТА-11 Белый гладкий']);
        $oak = Product::factory()->create(['name' => '085.001.205 Стенка МАРТА-11 Венге/Лоредо']);

        Livewire::test(ListProducts::class)
            ->callTableBulkAction('merge_into_variable', [$white, $oak])
            ->assertHasNoTableBulkActionErrors();

        $parent = Product::query()->where('name', 'Стенка МАРТА-11')->first();
        $this->assertNotNull($parent);
        $this->assertDatabaseHas('product_product_attributes', ['product_id' => $white->id, 'custom_value' => 'Белый гладкий']);
        $this->assertDatabaseHas('product_product_attributes', ['product_id' => $oak->id, 'custom_value' => 'Венге/Лоредо']);
    }

    public function test_detach_action_unlinks_variant_and_reloads_page(): void
    {
        [$parent, $a] = $this->mergedGroup();

        Livewire::test(ProductVariantsRelationManager::class, ['ownerRecord' => $parent, 'pageClass' => EditProduct::class])
            ->assertTableActionEnabled('detach', $a)
            ->callTableAction('detach', $a)
            ->assertHasNoTableActionErrors()
            ->assertRedirect();

        $this->assertNull($a->fresh()->parent_product_id);
        $this->assertSame(1, $parent->variants()->count());
    }

    public function test_detach_action_is_disabled_for_group_loaded_from_one_c(): void
    {
        [$parent, $a] = $this->mergedGroup();
        $parent->update(['external_id' => 'ext-parent']);

        Livewire::test(ProductVariantsRelationManager::class, ['ownerRecord' => $parent->fresh(), 'pageClass' => EditProduct::class])
            ->assertTableActionDisabled('detach', $a);

        $this->assertSame($parent->id, $a->fresh()->parent_product_id);
    }

    public function test_attach_action_links_selected_product_with_label(): void
    {
        [$parent] = $this->mergedGroup();
        $forgotten = Product::factory()->create(['name' => 'Стол серый']);

        $component = Livewire::test(ProductVariantsRelationManager::class, ['ownerRecord' => $parent, 'pageClass' => EditProduct::class])
            ->mountTableAction('attachExisting');

        // Форма открывается с одной пустой строкой — заполняем её, как это делает редактор
        $rowKey = array_key_first($component->get('mountedActions.0.data.items'));

        $component
            ->set("mountedActions.0.data.items.{$rowKey}.product_id", $forgotten->id)
            ->set("mountedActions.0.data.items.{$rowKey}.variant_label", 'Серый матовый')
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors()
            ->assertRedirect();

        $this->assertSame($parent->id, $forgotten->fresh()->parent_product_id);
        $this->assertDatabaseHas('product_product_attributes', ['product_id' => $forgotten->id, 'custom_value' => 'Серый матовый']);
    }

    public function test_attach_action_is_hidden_for_simple_product(): void
    {
        $simple = Product::factory()->create(['is_variable' => false]);

        Livewire::test(ProductVariantsRelationManager::class, ['ownerRecord' => $simple, 'pageClass' => EditProduct::class])
            ->assertTableActionHidden('attachExisting');
    }

    public function test_toggling_variable_only_changes_form_state(): void
    {
        $product = Product::factory()->create(['is_variable' => false, 'parent_product_id' => null]);

        Livewire::test(EditProduct::class, ['record' => $product->getKey()])
            ->set('data.is_variable', true)
            ->assertNoRedirect()
            ->assertDontSee('Добавить торговое предложение');

        $this->assertFalse($product->fresh()->isVariable());
    }

    public function test_save_and_stay_shows_variants_tab_without_reload(): void
    {
        $product = Product::factory()->create(['name' => 'Стол', 'is_variable' => false, 'parent_product_id' => null]);

        Livewire::test(EditProduct::class, ['record' => $product->getKey()])
            ->set('data.is_variable', true)
            ->call('saveAndStay')
            ->assertHasNoFormErrors()
            ->assertNoRedirect()
            ->assertSet('activeRelationManager', '0')
            ->assertSee('Атрибуты вариаций для этого товара');

        $this->assertTrue($product->fresh()->isVariable());
    }

    /**
     * @return array{0: Product, 1: Product, 2: Product}
     */
    public function test_offer_full_page_redirects_to_parent_instead_of_second_editor(): void
    {
        [$parent, $offer] = $this->mergedGroup();
        Livewire::test(EditProduct::class, ['record' => $offer->id])
            ->assertRedirect(\App\Filament\Resources\Products\ProductResource::getUrl('edit', ['record' => $parent]));
    }

    public function test_modal_saves_own_properties_and_variation_values_in_the_same_pivot(): void
    {
        [$parent, $offer] = $this->mergedGroup();
        $material = Attribute::create(['name' => 'Материал', 'slug' => 'test-material', 'type' => 'string', 'allow_custom_value' => true]);
        $variantAttribute = Attribute::ensureVariantAttribute();
        Livewire::test(ProductVariantsRelationManager::class, ['ownerRecord' => $parent, 'pageClass' => EditProduct::class])
            ->callTableAction('edit', $offer, data: [
                'name' => $offer->name,
                'sku' => $offer->sku,
                'price' => 1234,
                'stock' => 3,
                'state' => 'active',
                'variation_custom_'.$variantAttribute->id => 'Белый новый',
                'offer_attributes' => [['attribute_id' => $material->id, 'custom_value' => 'Металл']],
            ])->assertHasNoTableActionErrors();
        $this->assertDatabaseHas('product_product_attributes', ['product_id' => $offer->id, 'attribute_id' => $material->id, 'custom_value' => 'Металл']);
        $this->assertDatabaseHas('product_product_attributes', ['product_id' => $offer->id, 'attribute_id' => $variantAttribute->id, 'custom_value' => 'Белый новый']);
        $this->assertDatabaseCount('product_variant_attributes', 0);
        $this->assertSame(1234.0, (float) $offer->fresh()->price);
    }


    public function test_offer_modal_rejects_stale_background_pivot_without_losing_draft(): void
    {
        [$parent, $offer] = $this->mergedGroup();
        $variant = Attribute::ensureVariantAttribute();
        $field = 'variation_custom_'.$variant->id;
        $page = Livewire::test(ProductVariantsRelationManager::class, ['ownerRecord' => $parent, 'pageClass' => EditProduct::class])
            ->mountTableAction('edit', $offer);
        $draft = 'Черновик редактора';
        $page->set('mountedActions.0.data.name', $draft)->set('mountedActions.0.data.'.$field, $draft);
        app(\App\Actions\Product\SyncVariantVariationAttributesAction::class)->execute($offer, [$field => 'Фоновая правка'], $parent);
        $page->callMountedAction()->assertHasActionErrors(['name'])->assertActionDataSet(['name' => $draft, $field => $draft]);
        $this->assertSame($offer->name, $offer->fresh()->name);
        $this->assertDatabaseHas('product_product_attributes', ['product_id' => $offer->id, 'attribute_id' => $variant->id, 'custom_value' => 'Фоновая правка']);
    }

    protected function mergedGroup(): array
    {
        $a = Product::factory()->create(['name' => 'Стол белый']);
        $b = Product::factory()->create(['name' => 'Стол чёрный']);

        $parent = app(MergeProductsIntoVariableProductAction::class)->execute(
            new MergeProductsIntoVariableProductData(productIds: [$a->id, $b->id]),
        );

        return [$parent, $a->fresh(), $b->fresh()];
    }
}
