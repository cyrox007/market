<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\PrivatePriceLinks\PrivatePriceLinkResource;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\Product\Product;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\TestCase;

class ProductRolePermissionsTest extends TestCase
{
    public function test_content_and_commercial_permissions_are_separate(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $product = Product::factory()->create(['price' => 1000]);
        $manager = User::factory()->create()->assignRole('manager');
        $editor = User::factory()->create()->assignRole('editor');
        $viewer = User::factory()->create()->assignRole('viewer');

        $this->assertTrue($manager->can('updateCommercial', $product));
        $this->assertFalse($manager->can('update', $product));
        $this->assertFalse($manager->can('create', Product::class));
        $this->assertFalse($manager->can('update categories'));
        $this->assertTrue($manager->can('update orders'));
        $this->assertTrue($editor->can('updateCommercial', $product));
        $this->assertTrue($editor->can('update', $product));
        $this->assertTrue($editor->can('create', Product::class));
        $this->assertTrue($editor->can('update categories'));
        $this->assertFalse($editor->can('update orders'));
        $this->assertFalse($editor->can('delete', $product));
        $this->assertFalse($viewer->can('updateCommercial', $product));

        $this->actingAs($manager);
        $this->assertTrue(PrivatePriceLinkResource::canCreate());
        $this->actingAs($editor);
        $this->assertFalse(PrivatePriceLinkResource::canCreate());
    }

    public function test_manager_can_change_prices_without_editing_product_content(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $manager = User::factory()->create()->assignRole('manager');
        $product = Product::factory()->create(['name' => 'Original', 'price' => 1000, 'is_variable' => false]);
        $this->actingAs($manager);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));

        Livewire::test(ListProducts::class)
            ->assertTableActionHidden('edit', $product)
            ->callTableAction('editCommercialPrices', $product, data: ['product_id' => $product->id, 'price' => 1250, 'original_price' => 1500])
            ->assertHasNoTableActionErrors();

        $this->assertEquals(1250, $product->fresh()->price);
        $this->assertEquals(1500, $product->fresh()->original_price);
        $this->assertSame('Original', $product->fresh()->name);
    }
}
