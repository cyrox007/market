<?php

namespace Tests\Feature\Admin;

use App\Filament\Forms\AttributeValueSelect;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\RelationManagers\ProductVariantsRelationManager;
use App\Filament\Resources\Products\Schemas\ProductClassicForm;
use App\Models\Product\Attribute;
use App\Models\Product\AttributeValue;
use App\Models\Product\Product;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Schemas\Schema;
use Livewire\Livewire;
use ReflectionMethod;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProductLazyAttributeValuesTest extends TestCase
{
    public function test_edit_page_renders_saved_values_but_not_the_dictionary(): void
    {
        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('super_admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));

        $attribute = $this->attribute();
        $multiple = $this->attribute(true);
        $saved = $this->value($attribute, 'saved-single-value');
        $savedMultiple = $this->value($multiple, 'saved-multiple-value');
        $this->value($attribute, 'unused-single-dictionary-marker');
        $this->value($multiple, 'unused-multiple-dictionary-marker');
        $product = Product::factory()->create(['is_variable' => false]);
        $product->attributes()->attach($attribute->id, ['attribute_value_id' => $saved->id]);
        $product->attributes()->attach($multiple->id, ['attribute_value_id' => $savedMultiple->id]);

        Livewire::test(EditProduct::class, ['record' => $product->id])
            ->assertSee('saved-single-value')
            ->assertSee('saved-multiple-value')
            ->assertDontSee('unused-single-dictionary-marker')
            ->assertDontSee('unused-multiple-dictionary-marker');
    }

    public function test_options_and_search_are_scoped_and_selected_labels_are_not_limited(): void
    {
        $attribute = $this->attribute(true);
        $other = $this->attribute();
        $foreign = $this->value($other, 'foreign-dictionary-value');

        for ($i = 0; $i < 101; $i++) {
            $this->value($attribute, sprintf('option-%03d', $i));
        }

        $saved = $this->value($attribute, 'zz-saved-outside-first-page');
        $product = Product::factory()->create(['is_variable' => false]);
        $page = new EditProduct;
        $page->record = $product;
        $page->data = ['product_attributes' => [
            'first' => ['attribute_id' => $attribute->id, 'attribute_value_id' => [$saved->id], 'custom_value' => null],
        ]];

        $section = (new ReflectionMethod(ProductClassicForm::class, 'attributesSection'))->invoke(null);
        $schema = Schema::make($page)->model($product)->statePath('data')->operation('edit')->components([$section]);
        $repeater = $schema->getComponents()[0]->getChildComponents()[0];
        $select = collect($repeater->getChildSchema('first')->getComponents())
            ->first(fn ($component) => $component instanceof AttributeValueSelect);

        $this->assertInstanceOf(AttributeValueSelect::class, $select);
        $this->assertTrue($select->hasDynamicOptions());
        $this->assertTrue($select->hasDynamicSearchResults());
        $this->assertCount(100, $select->getOptionsForJs());
        $this->assertArrayNotHasKey($foreign->id, $select->getOptions());
        $this->assertArrayNotHasKey($saved->id, $select->getOptions());
        $this->assertSame([$saved->id => $saved->value], $select->getOptionLabels(false));
        $this->assertSame([$saved->id => $saved->value], $select->getSearchResults('zz-saved'));
        $this->assertSame([], $select->getSearchResults('foreign-dictionary'));

        $page->data['product_attributes']['first']['attribute_value_id'] = [$foreign->id];
        $this->assertSame([], $select->getOptionLabels(false));
    }

    public function test_offer_edit_modal_does_not_render_unused_variation_or_override_values(): void
    {
        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('super_admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));

        $variation = $this->attribute(true);
        $variation->update(['is_use_in_variations' => true]);
        $override = $this->attribute();
        $savedVariation = $this->value($variation, 'saved-offer-variation');
        $savedOverride = $this->value($override, 'saved-offer-override');
        $this->value($variation, 'unused-variation-dictionary-marker');
        $this->value($override, 'unused-override-dictionary-marker');
        $parent = Product::factory()->create(['is_variable' => true]);
        $parent->variationAttributeSelection()->attach($variation->id);
        $offer = Product::factory()->create(['parent_product_id' => $parent->id, 'is_variable' => false]);
        $offer->attributes()->attach($variation->id, ['attribute_value_id' => $savedVariation->id]);
        $offer->attributes()->attach($override->id, ['attribute_value_id' => $savedOverride->id]);

        Livewire::test(ProductVariantsRelationManager::class, [
            'ownerRecord' => $parent, 'pageClass' => EditProduct::class,
        ])
            ->mountTableAction('edit', $offer)
            ->assertSee('saved-offer-variation')
            ->assertSee('saved-offer-override')
            ->assertDontSee('unused-variation-dictionary-marker')
            ->assertDontSee('unused-override-dictionary-marker');
    }

    private function attribute(bool $multiple = false): Attribute
    {
        return Attribute::create([
            'name' => 'Материал',
            'slug' => 'material-'.fake()->uuid(),
            'type' => 'select',
            'is_multiple' => $multiple,
            'allow_custom_value' => true,
        ]);
    }

    private function value(Attribute $attribute, string $value): AttributeValue
    {
        return $attribute->values()->create(['value' => $value, 'slug' => $value, 'sort_order' => 0]);
    }
}
