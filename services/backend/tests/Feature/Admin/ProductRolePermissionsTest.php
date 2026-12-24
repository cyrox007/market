<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\PrivatePriceLinks\PrivatePriceLinkResource;
use App\Models\Product\Product;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Tests\TestCase;

class ProductRolePermissionsTest extends TestCase
{
    public function test_editor_gains_catalog_access_and_manager_keeps_existing_permissions(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $product = Product::factory()->create();
        $manager = User::factory()->create()->assignRole('manager');
        $editor = User::factory()->create()->assignRole('editor');
        $viewer = User::factory()->create()->assignRole('viewer');

        foreach ([$manager, $editor] as $operator) {
            $this->assertTrue($operator->can('update', $product));
            $this->assertTrue($operator->can('create', Product::class));
            $this->assertTrue($operator->can('update categories'));
            $this->assertTrue($operator->can('update attributes'));
            $this->assertFalse($operator->can('delete', $product));
        }
        $this->assertTrue($manager->can('update orders'));
        $this->assertTrue($manager->can('viewAny catalog_sync'));
        $this->assertFalse($editor->can('update orders'));
        $this->assertFalse($viewer->can('update', $product));

        $this->actingAs($manager);
        $this->assertTrue(PrivatePriceLinkResource::canCreate());
        $this->assertTrue(PrivatePriceLinkResource::canEdit(new \App\Models\Pricing\PrivatePriceLink));
        $this->assertTrue(PrivatePriceLinkResource::canDelete(new \App\Models\Pricing\PrivatePriceLink));
        $this->actingAs($editor);
        $this->assertFalse(PrivatePriceLinkResource::canCreate());
        $this->assertFalse(PrivatePriceLinkResource::canDelete(new \App\Models\Pricing\PrivatePriceLink));
    }
}
