<?php

require __DIR__.'/AndroidPilotFixtureGuard.php';
$directory=androidPilotFixtureGuard();
require __DIR__.'/../../vendor/autoload.php';
$app=require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\CustomerNotificationEvent;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\Product\Product;
use App\Models\User;
use App\Services\CustomerNotifications\OrderFacts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

set_exception_handler(static function(Throwable $error): never {fwrite(STDERR,'ANDROID_PILOT_FIXTURE_ERROR '.get_class($error)."\n");exit(1);});
Http::preventStrayRequests();Mail::fake();Queue::fake();
if (config('database.default')!=='sqlite'||DB::connection()->getDatabaseName()!==$directory.'/pilot.sqlite') {throw new RuntimeException('Wrong database');}
$mode=$argv[1]??'seed';
if($mode==='seed'){
    if(User::query()->exists()||Order::query()->exists())throw new RuntimeException('Not fresh fixture database');
    $password=getenv('MARKET_ANDROID_PILOT_FIXTURE_PASSWORD');
    if(!is_string($password)||!preg_match('/\A[a-zA-Z0-9]{16,64}\z/',$password))throw new RuntimeException('Synthetic credential required');
    $result=[];
    foreach(['A','B'] as $label){
        $email='android-pilot-'.strtolower($label).'@example.test';
        $user=User::factory()->create(['email'=>$email,'name'=>'Покупатель '.$label,'password'=>$password,'email_order_notifications'=>true]);
        $product=Product::factory()->create(['name'=>$label==='A'?'Тестовый шкаф':'Тестовый стол']);
        $order=Order::factory()->create(['user_id'=>$user->id,'number'=>'PILOT-'.$label.'-10'.($label==='A'?'1':'2'),'subtotal'=>10000,'total'=>10500,'delivery_cost'=>500,'delivery_type'=>'delivery','payment_method'=>'cash','contact_email'=>$email,'comment'=>null]);
        OrderItem::create(['order_id'=>$order->id,'product_id'=>$product->id,'quantity'=>2,'price'=>5000,'total'=>10000]);
        DB::transaction(fn()=>app(OrderFacts::class)->created($order));
        $event=CustomerNotificationEvent::visibleTo($user->id)->firstOrFail();
        $result[$label]=['user_id'=>$user->id,'order_id'=>$order->id,'number'=>$order->number,'item_name'=>$product->name,'title'=>$event->title,'notification_id'=>(string)$event->id];
    }
    file_put_contents($directory.'/fixture.json',json_encode($result,JSON_THROW_ON_ERROR));
    echo "ANDROID_PILOT_FIXTURE_SEEDED\n";
}elseif($mode==='expire-b'){
    $fixture=json_decode(file_get_contents($directory.'/fixture.json'),true,flags:JSON_THROW_ON_ERROR);
    $user=User::findOrFail($fixture['B']['user_id']);
    $count=$user->tokens()->where('name','like','market-android-pilot:%')->update(['expires_at'=>now()->subMinute()]);
    if($count!==1)throw new RuntimeException('Expected one active B session');
    echo "ANDROID_PILOT_FIXTURE_EXPIRED_B\n";
}elseif($mode==='verify'){
    $fixture=json_decode(file_get_contents($directory.'/fixture.json'),true,flags:JSON_THROW_ON_ERROR);
    $a=User::findOrFail($fixture['A']['user_id']);$b=User::findOrFail($fixture['B']['user_id']);
    if($a->email_order_notifications!==false||$b->email_order_notifications!==true||$a->tokens()->exists()
       ||CustomerNotificationEvent::findOrFail($fixture['A']['notification_id'])->read_at===null
       ||CustomerNotificationEvent::findOrFail($fixture['B']['notification_id'])->read_at!==null
       ||$b->tokens()->where('expires_at','>',now())->exists()||Order::count()!==2)throw new RuntimeException('Real native API state mismatch');
    echo "ANDROID_PILOT_BACKEND_STATE_PASS\n";
}else throw new RuntimeException('Unknown fixture mode');
Mail::assertNothingSent();
