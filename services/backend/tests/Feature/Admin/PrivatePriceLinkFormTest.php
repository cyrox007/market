<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\PrivatePriceLinks\Pages\CreatePrivatePriceLink;
use App\Filament\Resources\PrivatePriceLinks\Pages\EditPrivatePriceLink;
use App\Models\Pricing\PricingRule;
use App\Models\Pricing\PrivatePriceLink;
use App\Models\Product\Product;
use App\Models\User;
use App\Services\Product\SellableBundle;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PrivatePriceLinkFormTest extends TestCase
{
    public function test_create_simple_kit_shows_verified_composition_and_aggregate_price(): void
    {
        $this->authenticate();
        $root = Product::factory()->create(['name' => 'Тестовый шкаф', 'price' => 19890, 'is_variable' => false, 'is_sellable_bundle' => true]);
        $extra = Product::factory()->create(['name' => 'Тестовая антресоль', 'price' => 5950, 'is_variable' => false]);
        $root->sellableBundleComponents()->attach($extra->id, ['quantity' => 1, 'sort_order' => 0]);

        $page = Livewire::test(CreatePrivatePriceLink::class)
            ->assertSee('Цена за единицу, ₽')
            ->assertSee('Добавить товар')->assertDontSee('Тип ссылки');
        $row = $this->row($page);
        $page->set($row.'.product_id', $root->id)
            ->assertSee('Базовая стоимость комплекта')
            ->assertSee('25 840,00 ₽')
            ->assertSee('Тестовый шкаф')
            ->assertSee('Тестовая антресоль');
        $this->assertEquals(25840, $page->get($row.'.price'));
        $field = collect($page->instance()->getSchema('form')->getFlatComponents())
            ->first(fn ($component) => $component instanceof Select && $component->getName() === 'product_id');
        $option = $field->getSearchResults('Тестовый шкаф')[$root->id];
        $this->assertStringContainsString('Комплект · полная стоимость после выбора', $option);
        $this->assertStringNotContainsString('Базовая цена', $option);

        $page->assertSee('Совпадает с обычной стоимостью');
        $page->set($row.'.price', '19230.00')
            ->assertSee('19 230,00 ₽')
            ->assertSee('На 6 610,00 ₽ ниже')
            ->assertDontSee('Цена по ссылке выше обычной стоимости');
        $page->set($row.'.price', '27000.00')
            ->assertSee('27 000,00 ₽')
            ->assertSee('На 1 160,00 ₽ выше')
            ->assertSee('Цена по ссылке выше обычной стоимости. Покупатель заплатит указанную персональную цену при действующей ссылке.')
            ->assertDontSee('Покупатель получит меньшую цену.')
            ->assertDontSee('Скидка относительно обычной стоимости');

        // The preview itself must not persist a quote, alter component prices or create a private link.
        $this->assertSame(0, PrivatePriceLink::query()->count());
        $this->assertEquals(19890, $root->fresh()->price);
        $this->assertEquals(5950, $extra->fresh()->price);
    }

    public function test_edit_virtual_kit_shows_fixed_ordinary_total_and_preserves_saved_personal_price(): void
    {
        $this->authenticate();
        $root = Product::factory()->create(['is_variable' => true, 'is_sellable_bundle' => true]);
        $component = Product::factory()->create(['name' => 'Тестовая деталь', 'price' => 5950, 'is_variable' => false]);
        $component2 = Product::factory()->create(['name' => 'Тестовый корпус', 'price' => 19890, 'is_variable' => false]);
        $offer = Product::factory()->create(['parent_product_id' => $root->id, 'is_variable' => false, 'bundle_price' => 24000]);
        $root->sellableBundleGroups()->attach([$component->id, $component2->id]);
        app(SellableBundle::class)->saveOfferComposition($offer, [
            ['group_id' => $component->id, 'product_id' => $component->id, 'quantity' => 1],
            ['group_id' => $component2->id, 'product_id' => $component2->id, 'quantity' => 1],
        ]);
        $link = PrivatePriceLink::create(['name' => 'Тестовое предложение', 'product_id' => $offer->id,
            'price' => 19230, 'is_active' => true, 'starts_at' => now(), 'expires_at' => now()->addDay()]);

        $page = Livewire::test(EditPrivatePriceLink::class, ['record' => $link->id])
            ->assertSee('Базовая стоимость комплекта')
            ->assertSee('24 000,00 ₽')
            ->assertSee('19 230,00 ₽')
            ->assertSee('4 770,00 ₽')
            ->assertSee('Тестовая деталь')
            ->assertSee('Тестовый корпус')
            ->assertSee('Добавить товар')->assertDontSee('Тип ссылки');
        $row = $this->row($page);
        $this->assertEquals(19230, $page->get($row.'.price'));
        $page->set($row.'.product_id', $component->id);
        $this->assertEquals(19230, $page->get($row.'.price'), 'Changing SKU in edit must not overwrite the saved personal price silently');
        $this->assertEquals(19230, $link->fresh()->price);
        $this->assertSame((int) $offer->id, (int) $link->fresh()->product_id);
    }

    public function test_invalid_kit_has_no_misleading_aggregate_preview(): void
    {
        $this->authenticate();
        $root = Product::factory()->create(['price' => 19890, 'is_variable' => false, 'is_sellable_bundle' => true]);
        $page = Livewire::test(CreatePrivatePriceLink::class);
        $row = $this->row($page);
        $page->set($row.'.product_id', $root->id)
            ->assertSee('Не удалось рассчитать стоимость комплекта');
        $this->assertNull($page->get($row.'.price'));
        $this->assertSame(0, PrivatePriceLink::query()->count());
    }

    public function test_preview_uses_guest_public_price_not_staff_rule_or_private_offer(): void
    {
        $staff = $this->authenticate();
        $product = Product::factory()->create(['price' => 10000, 'is_variable' => false]);
        PricingRule::create(['name' => 'Тестовая публичная скидка', 'target_type' => 'products',
            'product_ids' => [$product->id], 'audience_type' => 'guests', 'is_active' => true,
            'adjustment_type' => 'fixed_price', 'amount' => 9000, 'priority' => 10]);
        PricingRule::create(['name' => 'Тестовая цена сотрудника', 'target_type' => 'products',
            'product_ids' => [$product->id], 'audience_type' => 'users', 'user_ids' => [$staff->id], 'is_active' => true,
            'adjustment_type' => 'fixed_price', 'amount' => 3000, 'priority' => 20]);
        $link = PrivatePriceLink::create(['name' => 'Тестовое закрытое предложение', 'product_id' => $product->id,
            'price' => 2000, 'is_active' => true, 'starts_at' => now(), 'expires_at' => now()->addDay()]);
        // A synthetic session grant is intentionally present; the admin preview does not use it.
        $this->withSession(['private_offer_grants' => [$product->id => $link->token_hash]]);
        $page = Livewire::test(EditPrivatePriceLink::class, ['record' => $link->id])
            ->assertSee('9 000,00 ₽')
            ->assertSee('2 000,00 ₽')
            ->assertSee('На 7 000,00 ₽ ниже')
            ->assertDontSee('Состав комплекта');
        $row = $this->row($page);
        $page->set($row.'.price', '9500.00')
            ->assertSee('9 500,00 ₽')
            ->assertSee('На 500,00 ₽ выше')
            ->assertSee('При действующем персональном предложении указанная цена товара или комплекта применяется без изменений независимо от региона, акций и иных ценовых правил.')
            ->assertDontSee('Покупатель получит меньшую цену.');
        $this->assertEquals(2000, $link->fresh()->price, 'Preview must not persist the edited price');
    }

    public function test_prepared_manager_offer_saves_multiple_rows_and_updates_without_replacing_token(): void
    {
        $this->authenticate();
        $first=Product::factory()->create(['name'=>'Тестовый шкаф','sku'=>'FIXTURE-01','price'=>19890,'is_variable'=>false]);
        $second=Product::factory()->create(['name'=>'Тестовый стол','sku'=>'FIXTURE-02','price'=>9000,'is_variable'=>false]);
        $items=[['product_id'=>$first->id,'price'=>16130,'quantity'=>1],['product_id'=>$second->id,'price'=>7500,'quantity'=>1]];
        $undo=\Filament\Forms\Components\Repeater::fake();
        try {
        Livewire::test(CreatePrivatePriceLink::class)->fillForm(['name'=>'Тестовое предложение','offer_items'=>$items,
            'starts_at'=>now(),'expires_at'=>now()->addDay()])->assertSee('23 630,00 ₽')->call('create')->assertHasNoFormErrors();
        $record=PrivatePriceLink::query()->sole();
        $this->assertTrue($record->is_prepared);$this->assertCount(2,$record->items);
        $token=$record->token_hash;
        $line=$record->items->first()->id;
        $items[0]['quantity']=2;
        Livewire::test(EditPrivatePriceLink::class,['record'=>$record->id])->fillForm(['offer_items'=>$items])->call('save')->assertHasNoFormErrors();
        $record->refresh();$this->assertSame($token,$record->token_hash);$this->assertSame($line,$record->items()->first()->id);
        $this->assertEquals(2,$record->items()->first()->quantity);
        } finally { $undo(); }
    }

    public function test_legacy_offer_can_be_edited_and_extended_in_the_same_form_and_keeps_its_url(): void
    {
        $staff = $this->authenticate();
        $first = Product::factory()->create(['name'=>'Первый товар','price'=>20000,'is_variable'=>false]);
        $second = Product::factory()->create(['name'=>'Второй товар','price'=>9000,'is_variable'=>false]);
        $record = PrivatePriceLink::create(['name'=>'Старое объявление','product_id'=>$first->id,'price'=>16130.01,
            'is_active'=>true,'starts_at'=>now()->subMinute(),'expires_at'=>now()->addDay()]);
        $token = $record->rotateToken();
        $url = $record->shareUrl();
        $hash = $record->token_hash;

        $this->get('/offer/'.$token)->assertRedirect('/product/'.$first->slug.'?offer='.$record->id);
        $this->actingAs($staff);
        $undo = \Filament\Forms\Components\Repeater::fake();
        try {
            $page = Livewire::test(EditPrivatePriceLink::class, ['record'=>$record->id])
                ->assertSee('Добавить товар')->assertDontSee('Тип ссылки');
            $row = $this->row($page);
            $this->assertEquals($first->id, $page->get($row.'.product_id'));
            $this->assertEquals('16130.01', $page->get($row.'.price'));
            $this->assertEquals(1, $page->get($row.'.quantity'));
            $page->fillForm(['name'=>'Уточнённое название'])->call('saveAndStay')->assertHasNoFormErrors();
            $this->assertFalse($record->fresh()->is_prepared);
            $this->assertSame(0, $record->items()->count());
            $this->assertSame($url, $record->fresh()->shareUrl());

            $stale = Livewire::test(EditPrivatePriceLink::class, ['record'=>$record->id]);
            $items = [
                ['product_id'=>$first->id,'price'=>'16130.01','quantity'=>1],
                ['product_id'=>$second->id,'price'=>'7500.00','quantity'=>2],
            ];
            $page->fillForm(['offer_items'=>$items])->assertSee('31 130,01 ₽')
                ->call('saveAndStay')->assertHasNoFormErrors();
            $record->refresh();
            $this->assertTrue($record->is_prepared);
            $this->assertSame($hash, $record->token_hash);
            $this->assertSame($url, $record->shareUrl());
            $this->assertSame([$first->id, $second->id], $record->items()->pluck('product_id')->map(fn($id)=>(int)$id)->all());
            $this->assertSame(['16130.01','7500.00'], $record->items()->pluck('price')->all());
            $stale->fillForm(['name'=>'Устаревшая форма'])->call('save')->assertHasFormErrors(['offer_items']);
            $this->assertSame('Уточнённое название', $record->fresh()->name);

            // A failed edit cannot modify the offer or its rows.
            $page->fillForm(['offer_items'=>[$items[0], $items[0]]])->call('save')->assertHasFormErrors();
            $this->assertSame(2, $record->items()->count());
            $this->assertSame($url, $record->fresh()->shareUrl());
            $second->update(['state'=>'inactive']);
            $page->fillForm(['offer_items'=>$items])->call('save')->assertHasFormErrors(['offer_items']);
            $this->assertSame(2, $record->items()->count());
            $this->assertSame($url, $record->fresh()->shareUrl());
        } finally {
            $undo();
        }
        // The same URL now opens the prepared checkout and old product-price grants lose authority.
        $this->withSession(['private_offer_grants'=>[$first->id=>$hash]]);
        $this->getJson('/api/v1/private-offers/current')->assertOk()->assertJsonCount(0,'offers');
        $this->get('/offer/'.$token)->assertRedirect('/checkout?offer='.$record->id.'&prepared=1');
        $this->getJson('/api/v1/products/'.$first->slug)->assertOk()->assertJsonPath('product.price',20000);
    }

    public function test_one_product_new_offer_needs_no_type_choice(): void
    {
        $this->authenticate();
        $product = Product::factory()->create(['is_variable'=>false]);
        $undo = \Filament\Forms\Components\Repeater::fake();
        try {
            Livewire::test(CreatePrivatePriceLink::class)->assertDontSee('Тип ссылки')
                ->fillForm(['name'=>'Одно предложение','offer_items'=>[
                    ['product_id'=>$product->id,'price'=>'1200.50','quantity'=>1],
                ],'expires_at'=>now()->addDay()])
                ->call('create')->assertHasNoFormErrors();
            $record = PrivatePriceLink::query()->sole();
            $this->assertTrue($record->is_prepared);
            $this->assertSame('1200.50',$record->items()->sole()->price);
            $this->assertNotNull($record->shareUrl());
        } finally {
            $undo();
        }
    }

    private function row($page): string
    {
        return 'data.offer_items.'.array_key_first($page->get('data.offer_items'));
    }

    private function authenticate(): User
    {
        Http::preventStrayRequests();
        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('super_admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));

        return $user;
    }
}
