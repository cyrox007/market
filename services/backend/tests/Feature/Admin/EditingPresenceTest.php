<?php
namespace Tests\Feature\Admin;
use App\Models\User;
use App\Models\Product\Product;
use App\Filament\Resources\Products\ProductResource;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
class EditingPresenceTest extends TestCase
{
 private function operator(string $name): User {
  Role::findOrCreate('super_admin','web');$u=User::factory()->create(['name'=>$name]);$u->assignRole('super_admin');return $u;
 }
 private function payload(Product $p,string $window,bool $edit=true):array {
  $t=['resource'=>ProductResource::getSlug(),'record'=>(string)$p->id];return ['actor_id'=>(string)auth('web')->id(),'window_id'=>$window,'targets'=>[$t],'editing'=>$edit?[$t]:[]];
 }
 public function test_heartbeat_is_visible_to_other_operator_and_expires():void {
  $p=Product::factory()->create();$a=$this->operator('Анна');$b=$this->operator('Борис');$w=(string)Str::uuid();$key=ProductResource::getSlug().':'.$p->id;
  $this->actingAs($a,'web')->postJson('/office/editing-presence',$this->payload($p,$w))->assertOk()->assertJsonPath('records.'.$key,[]);
  $this->actingAs($b,'web')->postJson('/office/editing-presence',$this->payload($p,(string)Str::uuid(),false))->assertOk()->assertJsonPath('records.'.$key,['Анна']);
  $this->travel(91)->seconds();
  $this->actingAs($b,'web')->postJson('/office/editing-presence',$this->payload($p,(string)Str::uuid(),false))->assertOk()->assertJsonPath('records.'.$key,[]);
 }
 public function test_release_only_removes_own_window():void {
  $p=Product::factory()->create();$a=$this->operator('Анна');$b=$this->operator('Борис');$w=(string)Str::uuid();
  $this->actingAs($a,'web')->postJson('/office/editing-presence',$this->payload($p,$w))->assertOk();
  $this->actingAs($b,'web')->deleteJson('/office/editing-presence',['actor_id'=>(string)auth('web')->id(),'window_id'=>$w])->assertOk();
  $this->assertDatabaseHas('admin_editing_presence',['user_id'=>$a->id,'window_id'=>$w]);
  $this->actingAs($a,'web')->deleteJson('/office/editing-presence',['actor_id'=>(string)auth('web')->id(),'window_id'=>$w])->assertOk();
  $this->assertDatabaseMissing('admin_editing_presence',['window_id'=>$w]);
 }
 public function test_viewer_can_read_but_cannot_mark_editing():void {
  $role=Role::findOrCreate('viewer','web');foreach(['viewAny products','view products'] as $n)$role->givePermissionTo(Permission::findOrCreate($n,'web'));
  $u=User::factory()->create();$u->assignRole($role);$p=Product::factory()->create();$window=(string)Str::uuid();
  $this->actingAs($u,'web')->postJson('/office/editing-presence',$this->payload($p,$window,false))->assertOk();
  $this->actingAs($u,'web')->postJson('/office/editing-presence',$this->payload($p,$window))->assertForbidden();
  $this->assertDatabaseCount('admin_editing_presence',0);
 }
 public function test_unregistered_resource_and_oversized_batch_are_rejected():void {
  $u=$this->operator('Анна');$this->actingAs($u,'web')->postJson('/office/editing-presence',['actor_id'=>(string)auth('web')->id(),'window_id'=>(string)Str::uuid(),'targets'=>[['resource'=>'App\\Models\\User','record'=>'1']]])->assertUnprocessable();
  $p=Product::factory()->create();$payload=$this->payload($p,(string)Str::uuid(),false);$payload['targets']=array_fill(0,31,$payload['targets'][0]);
  $this->actingAs($u,'web')->postJson('/office/editing-presence',$payload)->assertUnprocessable();
 }
 public function test_anonymous_access_is_denied():void {
  $this->postJson('/office/editing-presence',['actor_id'=>(string)auth('web')->id(),'window_id'=>(string)Str::uuid(),'targets'=>[]])->assertUnauthorized();
 }
 public function test_old_page_cannot_heartbeat_or_release_after_account_switch():void {
  $p=Product::factory()->create();$a=$this->operator('Анна');$b=$this->operator('Борис');$w=(string)Str::uuid();
  $this->actingAs($a,'web');$payload=$this->payload($p,$w);$this->postJson('/office/editing-presence',$payload)->assertOk();
  $this->actingAs($b,'web')->postJson('/office/editing-presence',$payload)->assertStatus(409);
  $this->actingAs($b,'web')->deleteJson('/office/editing-presence',['actor_id'=>(string)$a->id,'window_id'=>$w])->assertStatus(409);
  $this->assertDatabaseHas('admin_editing_presence',['user_id'=>$a->id,'window_id'=>$w]);
  $this->assertDatabaseMissing('admin_editing_presence',['user_id'=>$b->id]);
 }

 public function test_order_view_and_edit_are_grouped_by_employee_and_current_acl():void {
  $order=\App\Models\Order\Order::factory()->create();
  $role=Role::findOrCreate('manager','web');
  foreach(['viewAny orders','view orders','update orders'] as $name)$role->givePermissionTo(Permission::findOrCreate($name,'web'));
  $a=User::factory()->create(['name'=>'Анна']);$a->assignRole($role);
  $b=User::factory()->create(['name'=>'Борис']);$b->assignRole($role);
  $slug=\App\Filament\Resources\Orders\OrderResource::getSlug();$key=$slug.':'.$order->id;
  $window=(string)Str::uuid();
  $request=fn($user,$action,$id)=>['actor_id'=>(string)$user->id,'window_id'=>$id,'targets'=>[], 'page'=>['kind'=>'resource','resource'=>$slug,'action'=>$action,'record'=>(string)$order->id]];
  $this->actingAs($a,'web')->postJson('/office/editing-presence',$request($a,'view',$window))->assertOk()->assertJsonPath('presence.'.$key.'.view',[]);
  $this->actingAs($b,'web')->postJson('/office/editing-presence',$request($b,'view',(string)Str::uuid()))->assertOk()->assertJsonPath('presence.'.$key.'.view',['Анна']);
  $this->actingAs($a,'web')->postJson('/office/editing-presence',$request($a,'edit',(string)Str::uuid()))->assertOk()->assertJsonPath('presence.'.$key.'.view',['Борис'])->assertJsonPath('presence.'.$key.'.edit',[]);
  $this->actingAs($b,'web')->postJson('/office/editing-presence',$request($b,'edit',(string)Str::uuid()))->assertOk()->assertJsonPath('presence.'.$key.'.edit',['Анна'])->assertJsonPath('presence.'.$key.'.view',[]);
  $a->removeRole($role);$a->assignRole(Role::findOrCreate('editor','web'));
  $this->actingAs($b,'web')->postJson('/office/editing-presence',$request($b,'view',(string)Str::uuid()))->assertOk()->assertJsonPath('presence.'.$key.'.edit',[]);
  $this->actingAs($a->fresh(),'web')->postJson('/office/editing-presence',$request($a,'view',$window))->assertForbidden();
 }

 public function test_product_list_presence_queries_are_bounded():void {
  $products=Product::factory()->count(30)->create();
  $a=$this->operator('Анна');$b=$this->operator('Борис');$slug=ProductResource::getSlug();
  $this->actingAs($a,'web')->postJson('/office/editing-presence',$this->payload($products->first(),(string)Str::uuid()))->assertOk();
  $this->actingAs($b,'web');
  $measure=function($count)use($products,$slug,$b){
   $this->actingAs($b->fresh(),'web');
   \Illuminate\Support\Facades\DB::enableQueryLog();
   \Illuminate\Support\Facades\DB::flushQueryLog();
   $this->postJson('/office/editing-presence',['actor_id'=>(string)$b->id,'window_id'=>(string)Str::uuid(),'targets'=>$products->take($count)->map(fn($p)=>['resource'=>$slug,'record'=>(string)$p->id])->values()->all()])->assertOk();
   $queries=\Illuminate\Support\Facades\DB::getQueryLog();
   \Illuminate\Support\Facades\DB::disableQueryLog();
   return count($queries);
  };
  $measure(1); // Warm the same model/permission paths before both measured requests.
  $one=$measure(1);$many=$measure(30);
  fwrite(STDOUT, " P01 presence SQL: 1 object={$one}, 30 objects={$many} \n");
  $this->assertLessThanOrEqual($one+2,$many);
 }

 public function test_stale_product_form_cannot_overwrite_saved_name():void {
  $a=$this->operator('Анна');$b=$this->operator('Борис');$p=Product::factory()->create(['name'=>'Начальное имя']);
  \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin_sv'));
  $this->actingAs($a,'web');
  $first=\Livewire\Livewire::test(\App\Filament\Resources\Products\Pages\EditProduct::class,['record'=>$p->id]);
  $this->actingAs($b,'web');
  $second=\Livewire\Livewire::test(\App\Filament\Resources\Products\Pages\EditProduct::class,['record'=>$p->id]);
  $this->actingAs($a,'web');
  $first->fillForm(['name'=>'Изменение Анны'])->call('save',false)->assertHasNoFormErrors();
  $this->actingAs($b,'web');
  $second->fillForm(['name'=>'Изменение Бориса'])->call('save',false)->assertHasFormErrors(['name'])->assertSet('data.name','Изменение Бориса');
  $this->assertSame('Изменение Анны',$p->fresh()->name);
 }

 public function test_stale_order_contact_version_preserves_first_change():void {
  $user=$this->operator('Анна');$this->actingAs($user,'web');
  $order=\App\Models\Order\Order::factory()->create(['contact_name'=>'Первый']);
  $service=app(\App\Services\Order\OperatorOrder::class);
  $version=$service->contactVersion($order);
  $service->updateContacts($order->id,['contact_version'=>$version,'contact_name'=>'Анна']);
  try {
   $service->updateContacts($order->id,['contact_version'=>$version,'contact_name'=>'Борис']);
   $this->fail('Устаревший снимок должен быть отклонён');
  } catch (\Illuminate\Validation\ValidationException $error) {
   $this->assertArrayHasKey('contact_name',$error->errors());
  }
  $this->assertSame('Анна',$order->fresh()->contact_name);
 }

 public function test_direct_order_view_without_index_permission_remains_authorized():void {
  $order=\App\Models\Order\Order::factory()->create();
  $role=Role::findOrCreate('viewer','web');
  $user=User::factory()->create();$user->assignRole($role);
  $user->givePermissionTo(Permission::findOrCreate('view orders','web'));
  $this->actingAs($user,'web');
  $slug=\App\Filament\Resources\Orders\OrderResource::getSlug();
  $window=(string)Str::uuid();
  $payload=['actor_id'=>(string)$user->id,'window_id'=>$window,'targets'=>[], 'page'=>['kind'=>'resource','resource'=>$slug,'action'=>'view','record'=>(string)$order->id]];
  $this->postJson('/office/editing-presence',$payload)->assertOk();
  $this->assertDatabaseHas('admin_panel_presence',['user_id'=>$user->id,'record_key'=>(string)$order->id,'page_action'=>'view']);
  $payload['page']=['kind'=>'resource','resource'=>$slug,'action'=>'index'];
  $this->actingAs($user->fresh(),'web')->postJson('/office/editing-presence',$payload)->assertForbidden();
  $this->actingAs($user->fresh(),'web');
  \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin_sv'));
  $this->assertFalse(\App\Filament\Resources\Orders\OrderResource::canViewAny());
  $this->assertStringContainsString('orders',view('filament.editing-presence')->render());
 }

}
