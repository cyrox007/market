<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Products\Pages\EditProductCollection;
use App\Filament\Resources\Products\RelationManagers\ProductCollectionProductsRelationManager;
use App\Models\Product\Product;
use App\Models\Product\ProductCollection;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProductCollectionVariantTest extends TestCase
{
    public function test_sku_search_attaches_only_the_selected_offer_and_keeps_it_visible(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));

        $collection = ProductCollection::create(['name' => 'Хит продаж', 'slug' => 'featured', 'limit' => 13, 'is_active' => true]);
        $group = Product::factory()->create(['is_variable' => true]);
        $offer = Product::factory()->create(['parent_product_id' => $group->id, 'sku' => 'COLLECTION-123']);
        $other = Product::factory()->create(['parent_product_id' => $group->id, 'sku' => 'COLLECTION-123-OTHER']);
        Product::factory()->create(['parent_product_id' => $group->id, 'sku' => 'COLLECTION-123-INACTIVE', 'state' => 'inactive']);

        $component = Livewire::test(ProductCollectionProductsRelationManager::class, [
            'ownerRecord' => $collection, 'pageClass' => EditProductCollection::class,
        ])->mountTableAction('attach');
        $field = $component->instance()->getSchemaComponent('mountedActionSchema0.product_id');
        $this->assertInstanceOf(Select::class, $field);
        $this->assertSame([$offer->id, $other->id], array_keys($field->getSearchResults('COLLECTION-123')));
        $component->setTableActionData(['product_id' => $offer->id, 'sort_order' => 1])
            ->callMountedTableAction()->assertHasNoTableActionErrors()
            ->assertCanSeeTableRecords([$offer])->assertCanNotSeeTableRecords([$other]);

        $this->assertSame([$offer->id], $collection->getProductsForApi()->modelKeys());
    }
}
