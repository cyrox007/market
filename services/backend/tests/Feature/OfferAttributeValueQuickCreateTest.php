<?php

namespace Tests\Feature;

use App\Filament\Forms\AttributeValueSelect;
use App\Filament\Forms\ProductAttributeFormLookup;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\RelationManagers\ProductVariantsRelationManager;
use App\Models\Product\Attribute;
use App\Models\Product\AttributeValue;
use App\Models\Product\Product;
use App\Services\Product\OfferAttributeOverrides;
use Filament\Forms\Components\Repeater;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OfferAttributeValueQuickCreateTest extends TestCase
{
    public function test_create_option_selects_new_value_clears_custom_input_and_refreshes_cached_options(): void
    {
        $attribute = $this->attribute();
        $other = $this->attribute();
        $parent = Product::factory()->create(['is_variable' => true]);
        $rows = [
            'first' => ['attribute_id' => $attribute->id, 'attribute_value_id' => null, 'custom_value' => 'Ручное значение'],
            'second' => ['attribute_id' => $other->id, 'attribute_value_id' => null, 'custom_value' => 'Не изменять'],
        ];
        [$page, $select] = $this->form($parent, $rows);

        $lookup = ProductAttributeFormLookup::current();
        $this->assertSame([], $lookup->values($select, $attribute->id));
        $this->assertSame([], $select->getOptions());

        $this->createOption($page, $select, '  Ткань рогожка  ');
        $value = AttributeValue::where('attribute_id', $attribute->id)->sole();

        $this->assertSame('Ткань рогожка', $value->value);
        $this->assertEquals($value->id, $page->data['offer_attributes']['first']['attribute_value_id']);
        $this->assertNull($page->data['offer_attributes']['first']['custom_value']);
        $this->assertSame($rows['second'], $page->data['offer_attributes']['second']);
        $this->assertSame($value->value, $select->getOptions()[$value->id]);
        $this->assertSame($value->value, $lookup->values($select, $attribute->id)[$value->id]);

        $offer = Product::factory()->create(['parent_product_id' => $parent->id]);
        $overrides = app(OfferAttributeOverrides::class);
        $overrides->save($offer, $parent, $page->data['offer_attributes']);

        $this->assertDatabaseHas('product_product_attributes', [
            'product_id' => $offer->id,
            'attribute_id' => $attribute->id,
            'attribute_value_id' => $value->id,
            'custom_value' => null,
        ]);
        $this->assertDatabaseMissing('product_product_attributes', [
            'product_id' => $parent->id,
            'attribute_id' => $attribute->id,
        ]);
        $saved = collect($overrides->formData($offer, $parent))->firstWhere('attribute_id', $attribute->id);
        $this->assertEquals($value->id, $saved['attribute_value_id']);
    }

    public function test_multiple_select_preserves_existing_values_when_adding_a_new_one(): void
    {
        $attribute = $this->attribute(multiple: true);
        $old = $attribute->values()->create(['value' => 'Велюр', 'slug' => 'velour']);
        $parent = Product::factory()->create(['is_variable' => true]);
        [$page, $select] = $this->form($parent, [
            'first' => ['attribute_id' => $attribute->id, 'attribute_value_id' => [$old->id], 'custom_value' => null],
        ]);

        $this->assertTrue($select->isMultiple());
        $this->createOption($page, $select, 'Жаккард');
        $new = $attribute->values()->where('value', 'Жаккард')->sole();

        $this->assertEquals([$old->id, $new->id], $page->data['offer_attributes']['first']['attribute_value_id']);
    }

    public function test_creation_is_unavailable_without_attribute_and_blank_value_is_rejected(): void
    {
        $parent = Product::factory()->create(['is_variable' => true]);
        [$page, $select] = $this->form($parent, [
            'first' => ['attribute_id' => null, 'attribute_value_id' => null, 'custom_value' => null],
        ]);
        $this->assertTrue($select->isDisabled());
        $this->assertNull($select->getCreateOptionAction());

        $attribute = $this->attribute();
        [$page, $select] = $this->form($parent, [
            'first' => ['attribute_id' => $attribute->id, 'attribute_value_id' => null, 'custom_value' => 'Сохранить'],
        ]);

        try {
            $this->createOption($page, $select, '   ');
            $this->fail('Пустое значение должно быть отклонено.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('value', $exception->errors());
        }

        $this->assertSame(0, $attribute->values()->count());
        $this->assertSame('Сохранить', $page->data['offer_attributes']['first']['custom_value']);
    }

    private function attribute(bool $multiple = false): Attribute
    {
        return Attribute::create([
            'name' => 'Материал обивки',
            'slug' => 'material-'.fake()->uuid(),
            'type' => 'select',
            'allow_custom_value' => true,
            'is_multiple' => $multiple,
            'is_use_in_variations' => false,
        ]);
    }

    private function form(Product $parent, array $rows): array
    {
        $page = new EditProduct;
        $page->record = $parent;
        $page->data = ['offer_attributes' => $rows];
        $schema = ProductVariantsRelationManager::offerForm(
            Schema::make($page)->model(Product::class)->statePath('data')->operation('create'),
            $parent,
        );
        $section = collect($schema->getComponents())
            ->first(fn ($component) => $component instanceof Section
                && $component->getHeading() === 'Собственные данные предложения (необязательно)');
        $repeater = collect($section->getChildComponents())
            ->first(fn ($component) => $component instanceof Repeater && $component->getName() === 'offer_attributes');
        $select = collect($repeater->getChildSchema('first')->getComponents())
            ->first(fn ($component) => $component instanceof AttributeValueSelect);

        $this->assertInstanceOf(AttributeValueSelect::class, $select);

        return [$page, $select];
    }

    private function createOption(EditProduct $page, AttributeValueSelect $select, string $value): void
    {
        // Выполняем штатный обработчик Select Filament, включая установку состояния
        // и afterStateUpdated, а не только проверяем создание записи в справочнике.
        $action = $select->getCreateOptionAction();
        $this->assertNotNull($action);
        $action->livewire($page);
        $this->assertNull($action->getUrl());
        $this->assertTrue($action->isLivewireClickHandlerEnabled());

        ($action->getActionFunction())($action, [], $select, ['value' => $value], Schema::make($page));
    }
}
