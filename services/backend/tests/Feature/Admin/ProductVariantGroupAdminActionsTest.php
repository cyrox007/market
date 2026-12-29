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


    public function test_two_offer_forms_keep_independent_sibling_prices_and_drafts(): void
    {
        [$parent, $a, $b] = $this->mergedGroup();
        $a->update(['price' => 1000]);
        $b->update(['price' => 2000]);
        $options = ['ownerRecord' => $parent->fresh(), 'pageClass' => EditProduct::class];
        $first = Livewire::test(ProductVariantsRelationManager::class, $options)->mountTableAction('edit', $a->fresh());
        $second = Livewire::test(ProductVariantsRelationManager::class, $options)->mountTableAction('edit', $b->fresh());
        $first->set('mountedActions.0.data.price', 700)->callMountedAction()->assertHasNoActionErrors();
        $second->set('mountedActions.0.data.price', 1500)->callMountedAction()->assertHasNoActionErrors();
        $this->assertEquals(700, $a->fresh()->price);
        $this->assertEquals(1500, $b->fresh()->price);
        $this->assertEquals(700, $parent->fresh()->price);
    }

    public function test_linked_offer_price_edit_preserves_stale_background_price_and_auto_locks_new_value(): void
    {
        [$parent,$offer]=$this->mergedGroup();
        $offer->update(['external_id'=>'sku-linked','price'=>1200]);
        $options=['ownerRecord'=>$parent->fresh(),'pageClass'=>EditProduct::class];
        $page=Livewire::test(ProductVariantsRelationManager::class,$options)->mountTableAction('edit',$offer->fresh());
        $offer->updateQuietly(['price'=>1300]);
        $page->set('mountedActions.0.data.name','Other field')->callMountedAction()->assertHasNoActionErrors();
        $this->assertEquals(1300,$offer->fresh()->price);
        $this->assertFalse((bool)$offer->fresh()->onec_price_locked);
        $first=Livewire::test(ProductVariantsRelationManager::class,$options)->mountTableAction('edit',$offer->fresh());
        $second=Livewire::test(ProductVariantsRelationManager::class,$options)->mountTableAction('edit',$offer->fresh());
        $first->set('mountedActions.0.data.price',1400)->callMountedAction()->assertHasNoActionErrors();
        $second->set('mountedActions.0.data.price',1500)->callMountedAction()->assertHasActionErrors(['price']);
        $this->assertEquals(1400,$offer->fresh()->price);
        $this->assertTrue((bool)$offer->fresh()->onec_price_locked);
        Livewire::test(ProductVariantsRelationManager::class,$options)
            ->callTableAction('useOneCPrice',$offer->fresh())->assertHasNoTableActionErrors();
        $this->assertFalse((bool)$offer->fresh()->onec_price_locked);
        $this->assertEquals(1400,$offer->fresh()->price);
    }

    public function test_offer_modal_rejects_parent_and_own_attribute_changes(): void
    {
        [$parent, $offer] = $this->mergedGroup();
        $attribute = Attribute::create(['name' => 'Материал', 'slug' => 'p257-material', 'type' => 'string', 'allow_custom_value' => true]);
        app(\App\Services\Product\OfferAttributeOverrides::class)->save($offer, $parent, [['attribute_id' => $attribute->id, 'custom_value' => 'Дерево']]);
        $options = ['ownerRecord' => $parent, 'pageClass' => EditProduct::class];
        $page = Livewire::test(ProductVariantsRelationManager::class, $options)->mountTableAction('edit', $offer);
        $page->set('mountedActions.0.data.name', 'Другая цена и имя');
        app(\App\Services\Product\OfferAttributeOverrides::class)->save($offer, $parent, [['attribute_id' => $attribute->id, 'custom_value' => 'Металл']]);
        $page->callMountedAction()->assertHasActionErrors(['name'])->assertActionDataSet(['name' => 'Другая цена и имя']);
        $this->assertDatabaseHas('product_product_attributes', ['product_id' => $offer->id, 'attribute_id' => $attribute->id, 'custom_value' => 'Металл']);

        $page = Livewire::test(ProductVariantsRelationManager::class, $options)->mountTableAction('edit', $offer->fresh());
        $page->set('mountedActions.0.data.name', 'Черновик при изменении родителя');
        $parent->update(['description' => 'Изменили наследуемое описание']);
        $page->callMountedAction()->assertHasActionErrors(['name'])->assertActionDataSet(['name' => 'Черновик при изменении родителя']);
        $this->assertSame($offer->name, $offer->fresh()->name);
    }

    public function test_pivot_only_audit_and_rollback_are_atomic(): void
    {
        config(['activity_audit.enabled' => true]);
        [$parent, $offer] = $this->mergedGroup();
        $field = 'variation_custom_'.Attribute::ensureVariantAttribute()->id;
        $options = ['ownerRecord' => $parent, 'pageClass' => EditProduct::class];
        $eventCount = fn () => \App\Models\ActivityAuditEvent::query()->where('subject_type', 'product')->where('subject_id', $offer->id)
            ->where('event_type', 'product.aggregate_updated')->count();
        $page = Livewire::test(ProductVariantsRelationManager::class, $options)->mountTableAction('edit', $offer);
        $page->set('mountedActions.0.data.'.$field, 'Только pivot')->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame(1, $eventCount());
        $event = \App\Models\ActivityAuditEvent::query()->where('subject_id', $offer->id)->where('event_type', 'product.aggregate_updated')->sole();
        $this->assertContains('variant_attributes', $event->details['fields']);
        $this->assertStringNotContainsString('Только pivot', json_encode($event->details, JSON_UNESCAPED_UNICODE));

        $page = Livewire::test(ProductVariantsRelationManager::class, $options)->mountTableAction('edit', $offer->fresh());
        $page->set('mountedActions.0.data.'.$field, 'Будет отменено')->set('mountedActions.0.data.name', 'Исключение P257');
        Product::updating(function (Product $product): void {
            if ($product->name === 'Исключение P257') {
                throw new \RuntimeException('P257 rollback');
            }
        });
        try {
            $page->callMountedAction();
            $this->fail('Исключение обязано отменить составную запись');
        } catch (\RuntimeException $error) {
            $this->assertSame('P257 rollback', $error->getMessage());
        }
        $this->assertDatabaseHas('product_product_attributes', ['product_id' => $offer->id, 'custom_value' => 'Только pivot']);
        $this->assertDatabaseMissing('product_product_attributes', ['product_id' => $offer->id, 'custom_value' => 'Будет отменено']);
        $this->assertSame($offer->name, $offer->fresh()->name);
        $this->assertSame(1, $eventCount());
    }


    public function test_one_c_stock_update_conflicts_but_independent_reservation_does_not(): void
    {
        [$parent, $offer] = $this->mergedGroup();
        $sync = app(\App\Actions\Inventory\Sync\ApplyOneCStockSnapshotAction::class);
        $sync->execute($offer, [['stockId' => 'p257-stock', 'stockName' => 'P257 склад', 'count' => 10]]);
        $options = ['ownerRecord' => $parent, 'pageClass' => EditProduct::class];
        $page = Livewire::test(ProductVariantsRelationManager::class, $options)->mountTableAction('edit', $offer->fresh());
        $page->set('mountedActions.0.data.name', 'Черновик при изменении 1С');
        $sync->execute($offer, [['stockId' => 'p257-stock', 'stockName' => 'P257 склад', 'count' => 25]]);
        $page->callMountedAction()->assertHasActionErrors(['name'])->assertActionDataSet(['name' => 'Черновик при изменении 1С']);
        $this->assertEquals(25, $offer->warehouseStocks()->sole()->quantity);
        $this->assertNotSame('Черновик при изменении 1С', $offer->fresh()->name);

        $page = Livewire::test(ProductVariantsRelationManager::class, $options)->mountTableAction('edit', $offer->fresh());
        \Illuminate\Support\Facades\DB::table('product_warehouse_stocks')->where('product_id', $offer->id)->update(['reserved_quantity' => 2]);
        $page->set('mountedActions.0.data.name', 'Независимый резерв')->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame('Независимый резерв', $offer->fresh()->name);
        $this->assertEquals(2, $offer->warehouseStocks()->sole()->reserved_quantity);
        $this->assertEquals(25, $offer->warehouseStocks()->sole()->quantity);
    }


    public function test_removed_or_detached_offer_keeps_read_only_draft(): void
    {
        foreach (['detach', 'delete'] as $operation) {
            [$parent, $offer] = $this->mergedGroup();
            $options = ['ownerRecord' => $parent, 'pageClass' => EditProduct::class];
            $page = Livewire::test(ProductVariantsRelationManager::class, $options)->mountTableAction('edit', $offer);
            $draft = 'Нельзя сохранить '.$operation;
            $page->set('mountedActions.0.data.name', $draft);
            $this->assertSame($draft, $page->get('mountedActions.0.data.name'));
            $this->assertSame((int) $offer->id, $page->get('openedAggregateRecordIds.edit'));
            if ($operation === 'detach') {
                app(\App\Actions\Product\DetachVariantFromParentAction::class)->execute($offer);
                $this->assertNull($offer->fresh()->parent_product_id);
            } else {
                $offer->delete();
                $this->assertNull($offer->fresh());
            }
            // Реальный Livewire вызов. Filament обновляет partial action-modals; полный HTML
            // тестового wrapper после вызова может оставаться предыдущим. Проверяем состояние
            // и содержимое нативного Placeholder; отображение проверяет отдельный Chromium-сценарий.
            $page->call('callMountedAction');
            $this->assertSame($draft, $page->get('mountedActions.0.data.name'));
            $modal = $page->instance()->getMountedAction();
            $this->assertNotNull($modal);
            $this->assertSame('Предложение больше недоступно', (string) $modal->getModalHeading());
            $this->assertNull($modal->getModalSubmitAction());
            $components = array_values($page->instance()->getSchema('mountedActionSchema0')->getComponents());
            $this->assertCount(1, $components);
            $this->assertInstanceOf(\Filament\Forms\Components\Placeholder::class, $components[0]);
            $this->assertStringContainsString($draft, (string) $components[0]->getContent());
            if ($operation === 'detach') {
                $this->assertNull($offer->fresh()->parent_product_id);
                $this->assertNotSame($draft, $offer->fresh()->name);
            } else {
                $this->assertNull($offer->fresh());
            }
        }
    }


    public function test_common_stock_is_not_an_editable_field_in_current_warehouse_mode(): void
    {
        [$parent, $offer] = $this->mergedGroup();
        // Historical DB switch is ignored by the current accessor; do not re-enable old accounting.
        $settings = \App\Models\Settings\ProductStockSettings::getInstance();
        $settings->update(['warehouse_accounting_enabled' => false]);
        $this->assertFalse((bool) $settings->fresh()->getRawOriginal('warehouse_accounting_enabled'));
        $this->assertTrue(app(\App\Models\Settings\ProductStockSettings::class)->usesWarehouseAccounting());

        $offer->updateQuietly(['stock' => 10]);
        $page = Livewire::test(ProductVariantsRelationManager::class, ['ownerRecord' => $parent, 'pageClass' => EditProduct::class])
            ->mountTableAction('edit', $offer->fresh())
            ->assertFormFieldExists('stock', fn (\Filament\Forms\Components\TextInput $field): bool => $field->isHidden() && ! $field->isDehydrated());
        $offer->updateQuietly(['stock' => 25]);
        $page->set('mountedActions.0.data.name', 'Не изменять производный остаток')
            ->set('mountedActions.0.data.stock', 2)
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame('Не изменять производный остаток', $offer->fresh()->name);
        $this->assertSame(25, (int) $offer->fresh()->getRawOriginal('stock'));
    }

    public function test_conditional_common_stock_form_protects_legacy_mode_without_enabling_it(): void
    {
        // Проверяем условный контракт формы, не меняя действующий жёсткий getter в production.
        $this->mock(\App\Models\Settings\ProductStockSettings::class, function ($mock): void {
            $mock->shouldReceive('usesWarehouseAccounting')->andReturn(false);
        });
        [$parent, $offer] = $this->mergedGroup();
        $offer->updateQuietly(['stock' => 10]);
        $options = ['ownerRecord' => $parent, 'pageClass' => EditProduct::class];
        $page = Livewire::test(ProductVariantsRelationManager::class, $options)->mountTableAction('edit', $offer->fresh())
            ->assertFormFieldExists('stock', fn (\Filament\Forms\Components\TextInput $field): bool => $field->isVisible() && $field->isDehydrated());
        $page->set('mountedActions.0.data.stock', 12);
        $offer->updateQuietly(['stock' => 25]);
        $page->callMountedAction()->assertHasActionErrors(['name'])->assertActionDataSet(['stock' => 12]);
        $this->assertSame(25, (int) $offer->fresh()->getRawOriginal('stock'));
        Livewire::test(ProductVariantsRelationManager::class, $options)->mountTableAction('edit', $offer->fresh())
            ->set('mountedActions.0.data.stock', 30)->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame(30, (int) $offer->fresh()->getRawOriginal('stock'));
    }

    public function test_initial_offer_snapshot_and_relationship_fill_use_one_short_transaction(): void
    {
        [$parent, $offer] = $this->mergedGroup();
        $offer->updateQuietly(['price' => 1350]);
        app(\App\Actions\Inventory\Sync\ApplyOneCStockSnapshotAction::class)->execute(
            $offer, [['stockId' => 'p260-initial', 'stockName' => 'Склад открытия', 'count' => 17]],
        );
        \Illuminate\Support\Facades\Storage::fake(config('media-library.disk_name'));
        \Illuminate\Support\Facades\Queue::fake();
        $media = $offer->addMediaFromString(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/rZkAAAAASUVORK5CYII='))
            ->usingFileName('test.png')->toMediaCollection('images');
        $offer = $offer->fresh();
        $baseline = \Illuminate\Support\Facades\DB::transactionLevel();
        $snapshotSeen = false;
        $fillLevel = null;
        $relationshipLevels = [];
        \Illuminate\Support\Facades\DB::listen(function ($query) use ($baseline, $offer, &$snapshotSeen, &$fillLevel, &$relationshipLevels): void {
            $level = $query->connection->transactionLevel();
            // ORM заполняет связи склада и media отдельными select; снимок
            // запрашивает только определённые столбцы, а не select *.
            if ($snapshotSeen && preg_match('/^select\s+(?:[`"a-z_]+\.)?\*/i', $query->sql)) {
                foreach (['product_warehouse_stocks', 'media'] as $table) {
                    if (str_contains($query->sql, $table) && ! isset($relationshipLevels[$table])) {
                        $relationshipLevels[$table] = $level;
                    }
                }
            }
            if (! str_contains($query->sql, 'product_product_attributes') || ! in_array((int) $offer->id, array_map('intval', array_filter($query->bindings, 'is_numeric')), true)) {
                return;
            }
            $joined = str_contains(strtolower($query->sql), ' join ');
            if (! $joined && $level > $baseline) {
                $snapshotSeen = true;
            }
            if ($snapshotSeen && $joined && str_contains($query->sql, 'pivot_custom_value') && $fillLevel === null) {
                $fillLevel = $level;
            }
        });
        $field = 'variation_custom_'.Attribute::ensureVariantAttribute()->id;
        $original = \Illuminate\Support\Facades\DB::table('product_product_attributes')->where('product_id', $offer->id)
            ->where('attribute_id', Attribute::ensureVariantAttribute()->id)->value('custom_value');
        $page = Livewire::test(ProductVariantsRelationManager::class, ['ownerRecord' => $parent, 'pageClass' => EditProduct::class])
            ->mountTableAction('edit', $offer);
        $this->assertTrue($snapshotSeen, 'Снимок действительно прочитан в транзакции');
        $this->assertNotNull($fillLevel, 'Зафиксирована реальная загрузка pivot формы Filament');
        $this->assertGreaterThan($baseline, $fillLevel, 'Заполнение связанных полей должно происходить до освобождения блокировок снимка');
        $this->assertGreaterThan($baseline, $relationshipLevels['product_warehouse_stocks'] ?? 0);
        $this->assertGreaterThan($baseline, $relationshipLevels['media'] ?? 0);
        $this->assertSame($baseline, \Illuminate\Support\Facades\DB::transactionLevel(), 'После открытия транзакция освобождена');
        $page->assertActionDataSet([$field => $original]);
        $this->assertSame(1350.0, (float) $page->get('mountedActions.0.data.price'));
        $stockRows = array_values($page->get('mountedActions.0.data.warehouseStocks'));
        $this->assertCount(1, $stockRows);
        $this->assertEquals($offer->warehouseStocks()->sole()->warehouse_id, $stockRows[0]['warehouse_id']);
        $this->assertEquals(17, $stockRows[0]['quantity']);
        $this->assertContains($media->uuid, array_values($page->get('mountedActions.0.data.images')));
        app(\App\Actions\Product\SyncVariantVariationAttributesAction::class)->execute($offer, [$field => 'Изменено после открытия'], $parent);
        $page->set('mountedActions.0.data.'.$field, 'Черновик')->callMountedAction()->assertHasActionErrors(['name'])->assertActionDataSet([$field => 'Черновик']);
    }

    public function test_revoked_offer_or_parent_right_never_returns_previous_draft(): void
    {
        foreach ([
            ['offer', 'view', false],
            ['offer', 'view', true],
            ['offer', 'update', false],
            ['offer', 'update', true],
            ['parent', 'view', false],
            ['parent', 'update', true],
        ] as [$target, $permission, $detach]) {
            [$parent, $offer] = $this->mergedGroup();
            $user = User::factory()->create();
            $user->assignRole(Role::findOrCreate('editor', 'web'));
            foreach (['viewAny products', 'view products', 'update products'] as $name) {
                $user->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate($name, 'web'));
            }
            $this->actingAs($user);
            $deny = false;
            $deniedRecord = $target === 'offer' ? $offer : $parent;
            \Illuminate\Support\Facades\Gate::before(function (User $actor, string $ability, array $arguments) use ($user, $deniedRecord, $permission, &$deny): ?bool {
                $record = $arguments[0] ?? null;
                if ($deny && $actor->is($user) && $ability === $permission && $record instanceof Product && $record->is($deniedRecord)) {
                    return false;
                }
                return null;
            });
            $page = Livewire::test(ProductVariantsRelationManager::class, ['ownerRecord' => $parent, 'pageClass' => EditProduct::class])
                ->mountTableAction('edit', $offer);
            $draft = 'P260 запрещённый черновик';
            $page->set('mountedActions.0.data.name', $draft);
            $this->assertSame($draft, $page->get('mountedActions.0.data.name'));
            if ($detach) {
                app(\App\Actions\Product\DetachVariantFromParentAction::class)->execute($offer);
                $this->assertNull($offer->fresh()->parent_product_id);
            }
            $deny = true;
            if ($target === 'offer') {
                $this->assertTrue(\Illuminate\Support\Facades\Gate::forUser($user)->allows('update', $parent));
            }
            $this->assertFalse(\Illuminate\Support\Facades\Gate::forUser($user)->allows($permission, $deniedRecord->fresh()));
            $page->call('callMountedAction')->assertStatus(403)->assertDontSee($draft)->assertDontSee('Предложение больше недоступно');
            $this->assertNotSame($draft, $offer->fresh()->name);
        }
    }


    public function test_open_offer_rejects_both_directions_of_warehouse_mode_change(): void
    {
        // Штатный getter всегда возвращает true; подменяем только общий предикат
        // для проверки будущего условного контракта, не меняя production.
        $enabled = false;
        $this->mock(\App\Models\Settings\ProductStockSettings::class, function ($mock) use (&$enabled): void {
            $mock->shouldReceive('usesWarehouseAccounting')->andReturnUsing(function () use (&$enabled): bool {
                return $enabled;
            });
        });
        foreach ([false, true] as $initial) {
            $enabled = $initial;
            [$parent, $offer] = $this->mergedGroup();
            $offer->updateQuietly(['stock' => 10]);
            $page = Livewire::test(ProductVariantsRelationManager::class, ['ownerRecord' => $parent, 'pageClass' => EditProduct::class])
                ->mountTableAction('edit', $offer->fresh());
            $draft = 'Черновик при смене режима учета';
            $page->set('mountedActions.0.data.name', $draft);
            $enabled = ! $initial;
            $page->callMountedAction()->assertHasActionErrors(['name'])->assertActionDataSet(['name' => $draft]);
            $this->assertNotSame($draft, $offer->fresh()->name);
            $this->assertSame(10, (int) $offer->fresh()->getRawOriginal('stock'));
        }
    }

    public function test_opened_offer_identity_cannot_be_replaced_by_client(): void
    {
        [$parent, $offer, $sibling] = $this->mergedGroup();
        $page = Livewire::test(ProductVariantsRelationManager::class, ['ownerRecord' => $parent, 'pageClass' => EditProduct::class])
            ->mountTableAction('edit', $offer);
        $this->assertSame((int) $offer->id, $page->get('openedAggregateRecordIds.edit'));
        // Живой запрос Livewire обязан отвергнуть изменение подписанного ID.
        $this->expectException(\Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException::class);
        $page->set('openedAggregateRecordIds.edit', $sibling->id);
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
