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
    public function test_linked_price_edit_automatically_locks_and_context_action_releases(): void
    {
        config(['catalog_import.config.svetofor_1c.price_auto_enabled'=>true,'activity_audit.enabled'=>true]);
        $product = Product::factory()->create(['external_id'=>'linked','is_variable'=>false,'price'=>1200,'original_price'=>1500]);
        $page=Livewire::test(EditProduct::class,['record'=>$product->id])->assertFormFieldEnabled('price');
        $product->updateQuietly(['price'=>1300]);
        $page->fillForm(['name'=>'New name'])->call('save',false)->assertHasNoFormErrors();
        $this->assertEquals(1300,$product->fresh()->price);
        $this->assertFalse((bool)$product->fresh()->onec_price_locked);
        $this->assertSame('New name',$product->fresh()->name);
        $page->fillForm(['price'=>1400])->call('save',false)->assertHasNoFormErrors();
        $this->assertTrue((bool)$product->fresh()->onec_price_locked);
        $this->assertEquals(1400,$product->fresh()->price);
        $this->assertEquals(1500,$product->fresh()->original_price);
        $changes=\Illuminate\Support\Facades\DB::table('activity_audit_events')->where('subject_type','product')->where('subject_id',$product->id)
            ->where('event_type','product.updated')->pluck('details')->map(fn ($details)=>json_decode($details,true)['changes'] ?? []);
        $this->assertTrue($changes->contains(fn ($change)=>(bool)($change['onec_price_locked'][1]??false) && (float)($change['price'][1]??0)===1400.0));
        $warehouse=\App\Models\Inventory\Warehouse::create(['name'=>'Synthetic','external_id'=>'WH','source_type'=>'physical','stock_mode'=>'quantity']);
        $sync=app(\App\Actions\Inventory\Sync\ApplyOneCStockSnapshotAction::class);
        $result=$sync->execute($product,[['stockId'=>'WH','count'=>3]],'linked','1700.00',true);
        $this->assertSame('locked',$result['price_result']);
        $this->assertEquals(1400,$product->fresh()->price);
        Livewire::test(EditProduct::class,['record'=>$product->id])->callAction('useOneCPrice')->assertHasNoActionErrors();
        $this->assertFalse((bool)$product->fresh()->onec_price_locked);
        $this->assertEquals(1400,$product->fresh()->price);
        $this->assertEquals(1500,$product->fresh()->original_price);
        $this->assertSame('changed',$sync->execute($product,[['stockId'=>'WH','count'=>3]],'linked','1700.00',true)['price_result']);
        $this->assertEquals(1700,$product->fresh()->price);
        $this->assertEquals(1500,$product->fresh()->original_price);
    }

    public function test_stale_manual_price_conflict_preserves_first_edit_and_other_fields(): void
    {
        $product=Product::factory()->create(['external_id'=>'linked','is_variable'=>false,'price'=>1200]);
        $second=Livewire::test(EditProduct::class,['record'=>$product->id]);
        // A concurrent administrator committed the price and its lock; no unrelated field changed.
        $product->updateQuietly(['price'=>1300,'onec_price_locked'=>true]);
        $second->fillForm(['price'=>1500])->call('save',false)->assertHasFormErrors(['price']);
        $this->assertEquals(1300,$product->fresh()->price);
        $this->assertTrue((bool)$product->fresh()->onec_price_locked);
        $second->fillForm(['price'=>1200,'name'=>'Keep first price'])->call('save',false)->assertHasNoFormErrors();
        $this->assertEquals(1300,$product->fresh()->price);
        $this->assertTrue((bool)$product->fresh()->onec_price_locked);
        $this->assertSame('Keep first price',$product->fresh()->name);
    }

    public function test_unlinked_manual_price_does_not_create_onec_lock(): void
    {
        $product=Product::factory()->create(['external_id'=>null,'is_variable'=>false,'price'=>1200]);
        Livewire::test(EditProduct::class,['record'=>$product->id])->fillForm(['price'=>1300])->call('save',false)->assertHasNoFormErrors();
        $this->assertEquals(1300,$product->fresh()->price);
        $this->assertFalse((bool)$product->fresh()->onec_price_locked);
    }

    public function test_new_linked_product_price_is_protected_but_unlinked_and_derived_are_not(): void
    {
        Livewire::test(\App\Filament\Resources\Products\Pages\CreateProduct::class)->fillForm([
            'name'=>'Synthetic linked','slug'=>'synthetic-linked','sku'=>'synthetic-linked','external_id'=>'SYNTH-NEW',
            'price'=>1200,'stock'=>0,'state'=>'active',
        ])->call('create')->assertHasNoFormErrors();
        $new=Product::where('external_id','SYNTH-NEW')->firstOrFail();
        $this->assertTrue((bool)$new->onec_price_locked);
        $this->assertEquals(1200,$new->price);
        $helper=\App\Services\Product\ManualBasePrice::class;
        $this->assertArrayNotHasKey('onec_price_locked',$helper::createData(['price'=>1000]));
        $this->assertArrayNotHasKey('onec_price_locked',$helper::createData(['price'=>1000,'external_id'=>'ROOT','is_variable'=>true]));
        $this->assertArrayNotHasKey('onec_price_locked',$helper::createData(['price'=>1000,'external_id'=>'KIT','is_sellable_bundle'=>true]));
        $parent=Product::factory()->create(['is_variable'=>true]);
        $draft=['price'=>1000,'external_id'=>'NEW-OFFER','parent_product_id'=>$parent->id];
        $this->assertArrayNotHasKey('onec_price_locked',$helper::createData($draft,$parent,['price'=>'1000.00']));
        $this->assertTrue($helper::createData([...$draft,'price'=>1200],$parent,['price'=>'1000.00'])['onec_price_locked']);
    }

}
