<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\Product\Product;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Tables\Enums\FiltersLayout;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProductFilterDropdownTest extends TestCase
{
    public function test_deleting_a_parent_requires_removing_its_offers_first(): void
    {
        $parent = Product::factory()->create(['is_variable' => true]);
        $offer = Product::factory()->create(['parent_product_id' => $parent->id, 'state' => 'draft']);

        try {
            $parent->delete();
            $this->fail('A parent with a draft offer must not be deleted.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('product', $exception->errors());
        }

        $this->assertDatabaseHas('products', ['id' => $parent->id]);
        $this->assertDatabaseHas('products', ['id' => $offer->id, 'parent_product_id' => $parent->id]);
        $offer->delete();
        $this->assertTrue($parent->delete());
    }

    public function test_search_shows_one_parent_with_matching_offer_and_preserves_orphans(): void
    {
        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('super_admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));

        $parent = Product::factory()->create(['is_variable' => true]);
        $offer = Product::factory()->create([
            'parent_product_id' => $parent->id, 'sku' => 'TEST-OFFER-364082', 'external_id' => '364082',
        ]);
        $orphan = Product::factory()->create(['parent_product_id' => 999999, 'sku' => 'TEST-ORPHAN-364083']);

        Livewire::test(ListProducts::class)
            ->assertCanSeeTableRecords([$parent])
            ->assertCanNotSeeTableRecords([$offer, $orphan])
            ->searchTable('364082')->assertCanSeeTableRecords([$parent])->assertCanNotSeeTableRecords([$offer])
            ->assertSee('Найдено ТП: '.$offer->name)->assertSee('364082')
            ->searchTable('TEST-ORPHAN-364083')->assertCanSeeTableRecords([$orphan])
            ->assertSee('Торговое предложение без родительской карточки');
    }

    public function test_filters_use_modal_without_fixed_positioning_override(): void
    {
        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('super_admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));

        $page = Livewire::test(ListProducts::class)->assertSuccessful();
        $table = $page->instance()->getTable();
        $this->assertSame(FiltersLayout::Modal, $table->getFiltersLayout());

        foreach ($table->getFiltersFormSchema() as $group) {
            $this->assertStringNotContainsString(
                'fi-fixed-positioning-context',
                $group->getExtraAttributes()['class'] ?? '',
            );
        }
    }
}
