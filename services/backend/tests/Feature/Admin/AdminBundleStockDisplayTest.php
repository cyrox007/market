<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\RelationManagers\ProductVariantsRelationManager;
use App\Models\Inventory\Warehouse;
use App\Models\Product\Product;
use App\Models\User;
use App\Services\Product\AdminBundleStockDisplay;
use App\Services\Product\SellableBundle;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminBundleStockDisplayTest extends TestCase
{
    private function fixture(): array
    {
        $root = Product::factory()->create(['name' => 'Комплект', 'is_variable' => true, 'is_sellable_bundle' => true, 'stock' => 0]);
        $group = Product::factory()->create(['is_variable' => true, 'sold_only_in_bundle' => true]);
        $top = Product::factory()->create(['sold_only_in_bundle' => true, 'price' => 6870]);
        $root->sellableBundleGroups()->attach([$group->id => ['sort_order' => 0], $top->id => ['sort_order' => 1]]);
        $lp = Warehouse::create(['name' => 'Липецк', 'is_active' => true, 'stock_mode' => 'quantity', 'source_type' => 'physical']);
        $other = Warehouse::create(['name' => 'Тула', 'is_active' => true, 'stock_mode' => 'quantity', 'source_type' => 'physical']);
        $inactive = Warehouse::create(['name' => 'Неактивный', 'is_active' => false, 'stock_mode' => 'quantity', 'source_type' => 'physical']);
        $lp->productStocks()->create(['product_id' => $top->id, 'quantity' => 243]);
        $other->productStocks()->create(['product_id' => $top->id, 'quantity' => 10]);
        $inactive->productStocks()->create(['product_id' => $top->id, 'quantity' => 999]);
        $offers = []; $parts = [];
        foreach ([110,187,213] as $i => $count) {
            $sku = Product::factory()->create(['parent_product_id' => $group->id, 'price' => 25470]);
            $offer = Product::factory()->create(['parent_product_id' => $root->id, 'name' => 'Цвет '.($i+1), 'sku' => 'KIT-'.($i+1), 'external_id' => 'CODE-'.($i+1), 'stock' => 0]);
            app(SellableBundle::class)->saveOfferComposition($offer, [
                ['group_id' => $group->id, 'product_id' => $sku->id, 'quantity' => 1],
                ['group_id' => $top->id, 'product_id' => $top->id, 'quantity' => 1],
            ]);
            $lp->productStocks()->create(['product_id' => $sku->id, 'quantity' => $count]);
            $inactive->productStocks()->create(['product_id' => $sku->id, 'quantity' => 999]);
            if ($i === 0) { $other->productStocks()->create(['product_id' => $sku->id, 'quantity' => 20]); }
            $offers[] = $offer; $parts[] = $sku;
        }
        return [$root, $offers, $top, $lp, $other, $parts];
    }

    public function test_batched_physical_stock_and_shared_components_never_sum_variants(): void
    {
        [$root, $offers, $top, $lp, $other, $parts] = $this->fixture();
        config(['bundles.multi_warehouse_enabled' => false]);
        $records = Product::whereIn('id', [$root->id, ...collect($offers)->pluck('id')->all(), $parts[0]->id])->get()->keyBy('id');
        $before = DB::table('product_warehouse_stocks')->orderBy('id')->get()->toArray();
        $service = app(AdminBundleStockDisplay::class);
        DB::enableQueryLog(); DB::flushQueryLog();
        $parent = $service->forRecord($records[$root->id], $records)['bundle'];
        $queries = count(DB::getQueryLog());
        $this->assertLessThanOrEqual(10, $queries);
        $this->assertSame(213, $parent['total']);
        $this->assertSame(213, $parent['warehouses'][$lp->id]['count']);
        $this->assertSame(10, $parent['warehouses'][$other->id]['count']);
        $this->assertCount(2, $parent['warehouses']);
        foreach ($offers as $i => $offer) {
            $projection = $service->forRecord($records[$offer->id], $records)['bundle'];
            $this->assertSame([110,187,213][$i], $projection['total']);
        }
        $this->assertNull($service->forRecord($records[$parts[0]->id], $records)['bundle']);
        $this->assertSame($queries, count(DB::getQueryLog()), 'every row/column must reuse the page projection');
        DB::disableQueryLog();
        $this->assertEquals($before, DB::table('product_warehouse_stocks')->orderBy('id')->get()->toArray());
        $this->assertEquals(0, $offers[0]->fresh()->stock);
        DB::table('product_warehouse_stocks')->where('warehouse_id', $lp->id)->where('product_id', $top->id)->update(['reserved_quantity' => 100]);
        DB::table('cart_stock_reservations')->insert(['owner_hash' => str_repeat('a',64), 'warehouse_id' => $lp->id, 'product_id' => $top->id, 'quantity' => 20, 'expires_at' => now()->addHour(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('cart_stock_reservations')->insert(['owner_hash' => str_repeat('b',64), 'warehouse_id' => $lp->id, 'product_id' => $top->id, 'quantity' => 90, 'expires_at' => now()->subHour(), 'created_at' => now(), 'updated_at' => now()]);
        $records = Product::whereIn('id', [$root->id, ...collect($offers)->pluck('id')->all()])->get()->keyBy('id');
        $this->assertSame(123, $service->forRecord($records[$root->id], $records)['bundle']['total']);
        $this->assertSame(110, $service->forRecord($records[$offers[0]->id], $records)['bundle']['total']);
        $this->assertSame(123, $service->forRecord($records[$offers[1]->id], $records)['bundle']['total']);
        config(['bundles.multi_warehouse_enabled' => true]);
        $records = Product::whereIn('id', [$root->id, ...collect($offers)->pluck('id')->all()])->get()->keyBy('id');
        $this->assertSame(130, $service->forRecord($records[$offers[0]->id], $records)['bundle']['total']);
        $this->assertSame(133, $service->forRecord($records[$root->id], $records)['bundle']['total']);
        $offers[1]->sellableBundleComponents()->detach($top->id);
        $records = Product::whereIn('id', [$root->id, $offers[1]->id])->get()->keyBy('id');
        $invalid = $service->forRecord($records[$offers[1]->id], $records)['bundle'];
        $this->assertFalse($invalid['configured']); $this->assertSame(0, $invalid['total']);
    }

    public function test_real_filament_catalog_and_offer_table_show_one_parent_and_derived_stock(): void
    {
        [$root, $offers] = $this->fixture();
        config(['bundles.multi_warehouse_enabled' => false]);
        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create(); $user->assignRole('super_admin'); $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        $page = Livewire::test(ListProducts::class)->assertSuccessful();
        $page->assertTableColumnStateSet('stock_display', 213, $root)->assertSee('макс. по ТП');
        $page->searchTable('CODE-1')->assertCanSeeTableRecords([$root])->assertCanNotSeeTableRecords($offers)
            ->assertTableColumnStateSet('stock_display', 110, $root)->assertTableColumnStateSet('sku', 'KIT-1', $root)
            ->assertSee('Найдено ТП: Цвет 1')->assertSee('Липецк: 110');
        $page->searchTable('CODE-2')->assertCanSeeTableRecords([$root])->assertCanNotSeeTableRecords($offers)
            ->assertTableColumnStateSet('stock_display', 187, $root)->assertSee('Липецк: 187');
        Livewire::test(ProductVariantsRelationManager::class, ['ownerRecord' => $root, 'pageClass' => EditProduct::class])
            ->assertCanSeeTableRecords($offers)->assertTableColumnStateSet('stock', 110, $offers[0])
            ->assertTableColumnStateSet('stock', 213, $offers[2])->assertSee('Липецк: 213');
    }
}
