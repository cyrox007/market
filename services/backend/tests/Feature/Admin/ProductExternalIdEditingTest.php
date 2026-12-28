<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Products\Pages\EditProduct;
use App\Models\Product\Product;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProductExternalIdEditingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('super_admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
    }

    public function test_empty_code_is_editable_and_can_be_saved_once(): void
    {
        $product = Product::factory()->create(['external_id' => null, 'parent_product_id' => null, 'is_variable' => false]);
        Livewire::test(EditProduct::class, ['record' => $product->id])->assertFormFieldEnabled('external_id')
            ->fillForm(['external_id' => '  code-from-1c  '])->call('save', false)->assertHasNoFormErrors()
            ->assertFormFieldDisabled('external_id');
        $this->assertSame('code-from-1c', $product->fresh()->external_id);
        Livewire::test(EditProduct::class, ['record' => $product->id])->assertFormFieldDisabled('external_id');
    }

    public function test_filled_code_is_not_overwritten_by_the_form(): void
    {
        $product = Product::factory()->create(['external_id' => 'original-code', 'parent_product_id' => null, 'is_variable' => false]);
        Livewire::test(EditProduct::class, ['record' => $product->id])->assertFormFieldDisabled('external_id')
            ->set('data.external_id', 'other-code')->call('save')->assertHasNoFormErrors();
        $this->assertSame('original-code', $product->fresh()->external_id);
    }

    public function test_stale_empty_form_cannot_overwrite_a_code_saved_by_another_operator(): void
    {
        $product = Product::factory()->create(['external_id' => null, 'parent_product_id' => null, 'is_variable' => false]);
        $page = Livewire::test(EditProduct::class, ['record' => $product->id]);
        $product->update(['external_id' => 'saved-by-another-operator']);
        $page->fillForm(['external_id' => 'stale-code'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('saved-by-another-operator', $product->fresh()->external_id);
    }
    public function test_linked_price_is_read_only_until_operator_explicitly_locks_it(): void
    {
        config([
            'catalog_import.config.svetofor_1c.stock_auto_enabled'=>false,
            'catalog_import.config.svetofor_1c.stock_bulk_enabled'=>true,
            'catalog_import.config.svetofor_1c.price_auto_enabled'=>true,
        ]);
        $product = Product::factory()->create(['external_id'=>'linked','is_variable'=>false,'price'=>1200,'original_price'=>1500]);
        $run = \Illuminate\Support\Facades\DB::table('catalog_transfer_runs')->insertGetId(['status'=>'running','apply_enabled'=>true]);
        $file = \Illuminate\Support\Facades\DB::table('catalog_transfer_files')->insertGetId(['run_id'=>$run,'name'=>'synthetic','path'=>'synthetic','mapping'=>'{}','status'=>'done']);
        \Illuminate\Support\Facades\DB::table('catalog_transfer_rows')->insert(['run_id'=>$run,'file_id'=>$file,'row_number'=>1,'code'=>'linked','status'=>'applied',
            'applied_product_id'=>$product->id,'source'=>'{}','price'=>1200,'table_applied_at'=>now()]);
        $page = Livewire::test(EditProduct::class, ['record'=>$product->id])->assertFormFieldDisabled('price');
        $product->updateQuietly(['price'=>1300]);
        $page->fillForm(['name'=>'New name'])->call('save')->assertHasFormErrors(['name']);
        $this->assertEquals(1300,$product->fresh()->price);
        Livewire::test(EditProduct::class, ['record'=>$product->id])
            ->assertFormFieldDisabled('price')
            ->fillForm(['onec_price_locked'=>true])->assertFormFieldEnabled('price')
            ->fillForm(['price'=>1400])->call('save')->assertHasNoFormErrors();
        $this->assertTrue((bool)$product->fresh()->onec_price_locked);
        $this->assertEquals(1400,$product->fresh()->price);
        $this->assertEquals(1500,$product->fresh()->original_price);
    }

}
