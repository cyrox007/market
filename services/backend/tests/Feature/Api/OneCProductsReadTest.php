<?php

namespace Tests\Feature\Api;

use App\Models\Inventory\Warehouse;
use App\Models\Product\Product;
use App\Models\User;
use App\Services\Integration\OneCOrdersAccessTokens;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OneCProductsReadTest extends TestCase
{
    private const URL = '/api/v1/integration/1c/products';
    private const TOKEN = 'test-only-1c-products-token-with-at-least-32-characters';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'onec_orders_read.enabled' => true,
            'onec_orders_read.token' => self::TOKEN,
            'onec_orders_read.per_minute' => 120,
        ]);
    }

    private function listProducts(array $query = [])
    {
        return $this->withHeader('X-1C-Orders-Token', self::TOKEN)
            ->getJson(self::URL.($query ? '?'.http_build_query($query) : ''));
    }

    public function test_reuses_existing_read_token_but_rejects_write_only_and_revoked_tokens(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->withHeader('X-1C-Orders-Token', 'wrong')->getJson(self::URL)->assertUnauthorized();
        $this->listProducts()->assertOk();
        config(['onec_orders_read.enabled' => false]);
        $this->listProducts()->assertUnauthorized();

        $actor = User::factory()->create();
        $tokens = app(OneCOrdersAccessTokens::class);
        $read = $tokens->issue('Reader', null, [], $actor->id, null, [OneCOrdersAccessTokens::READ_PRODUCTS_ABILITY]);
        $write = $tokens->issue('Writer', null, [], $actor->id, null, [OneCOrdersAccessTokens::WRITE_STATUS_ABILITY]);
        $this->withHeader('X-1C-Orders-Token', $write['token'])->getJson(self::URL)->assertUnauthorized();
        $response = $this->withHeader('X-1C-Orders-Token', $read['token'])->getJson(self::URL)->assertOk();
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->getJson('/api/v1/integration/1c/orders')->assertUnauthorized();
        $orders = $tokens->issue('Orders only', null, [], $actor->id);
        $this->withHeader('X-1C-Orders-Token', $orders['token'])->getJson(self::URL)->assertUnauthorized();
        $this->getJson('/api/v1/integration/1c/orders')->assertOk();
        $combined = $tokens->issue('Combined', null, [], $actor->id, null, [
            OneCOrdersAccessTokens::READ_ABILITY,
            OneCOrdersAccessTokens::READ_PRODUCTS_ABILITY,
            OneCOrdersAccessTokens::WRITE_STATUS_ABILITY,
        ]);
        $this->withHeader('X-1C-Orders-Token', $combined['token'])->getJson(self::URL)->assertOk();
        $this->getJson('/api/v1/integration/1c/orders')->assertOk();
        $tokens->revoke($read['id'], $actor->id);
        $this->withHeader('X-1C-Orders-Token', $read['token'])->getJson(self::URL)->assertUnauthorized();
    }

    public function test_exports_individual_skus_and_own_prices_and_codes_with_cursor(): void
    {
        $simple = Product::factory()->create(['sku' => '00100', 'external_id' => 'one-100', 'price' => 1200.25, 'original_price' => 1500]);
        $parent = Product::factory()->create(['is_variable' => true, 'external_id' => 'parent', 'state' => 'draft']);
        $variant = Product::factory()->create(['parent_product_id' => $parent->id, 'sku' => '00200', 'external_id' => null, 'price' => 2400]);
        $hidden = Product::factory()->create(['parent_product_id' => $parent->id]);
        DB::table('products')->where('id', $hidden->id)->update(['state' => 'inactive']);

        $first = $this->listProducts(['limit' => 1, 'status' => 'active'])->assertOk()
            ->assertJsonPath('data.0.id', $simple->id)
            ->assertJsonPath('data.0.sku', '00100')
            ->assertJsonPath('data.0.external_id', 'one-100')
            ->assertJsonPath('data.0.price', '1200.25')
            ->assertJsonPath('data.0.original_price', '1500.00')
            ->assertJsonPath('meta.next_after_id', $simple->id)
            ->assertJsonCount(3, 'meta');

        Product::factory()->create();
        $this->listProducts(['limit' => 1, 'status' => 'active', 'after_id' => $first->json('meta.next_after_id'), 'snapshot_max_id' => $first->json('meta.snapshot_max_id')])
            ->assertOk()->assertJsonPath('data.0.id', $variant->id)
            ->assertJsonPath('data.0.parent_id', $parent->id)
            ->assertJsonPath('data.0.external_id', null)
            ->assertJsonPath('data.0.sku', '00200')
            ->assertJsonPath('data.0.price', '2400.00')
            ->assertJsonPath('meta.next_after_id', null)
            ->assertJsonCount(3, 'meta');

        $this->listProducts(['sku' => '00100', 'external_id' => 'one-100'])->assertOk()->assertJsonCount(1, 'data');
        $this->listProducts(['sku' => '00100', 'external_id' => 'wrong'])->assertOk()->assertJsonCount(0, 'data');
        $this->listProducts(['product_id' => $parent->id])->assertOk()->assertJsonPath('data.0.type', 'group')->assertJsonPath('data.0.status', 'draft');
        $this->listProducts(['status' => 'inactive'])->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $hidden->id)->assertJsonPath('data.0.status', 'inactive');
        $this->listProducts(['status' => 'draft'])->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $parent->id);
        $this->listProducts()->assertOk()->assertJsonCount(5, 'data');
        $this->listProducts(['status' => 'unknown'])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->listProducts(['limit' => 101])->assertUnprocessable();
        $this->listProducts(['after_id' => 3, 'snapshot_max_id' => 2])->assertUnprocessable();
    }

    public function test_reads_warehouse_stock_and_reservations_not_legacy_product_stock(): void
    {
        $product = Product::factory()->create(['stock' => 999]);
        $warehouse = Warehouse::create(['name' => 'Warehouse', 'external_id' => 'WH-A', 'source_type' => 'physical', 'stock_mode' => 'quantity', 'is_active' => true]);
        $stock = $warehouse->productStocks()->create(['product_id' => $product->id, 'quantity' => 10]);
        DB::table('product_warehouse_stocks')->where('id', $stock->id)->update(['reserved_quantity' => 2]);

        $zero = Warehouse::create(['name' => 'Empty', 'external_id' => 'WH-Z', 'source_type' => 'physical', 'stock_mode' => 'quantity', 'is_active' => true]);
        $zero->productStocks()->create(['product_id' => $product->id, 'quantity' => 0]);
        $inactive = Warehouse::create(['name' => 'Inactive', 'source_type' => 'physical', 'stock_mode' => 'quantity', 'is_active' => false]);
        $inactive->productStocks()->create(['product_id' => $product->id, 'quantity' => 99]);
        $supplier = Warehouse::create(['name' => 'Supplier', 'source_type' => 'supplier', 'stock_mode' => 'availability', 'is_active' => true]);
        $supplier->productAvailabilities()->create(['product_id' => $product->id, 'available_to_order' => true]);
        foreach ([1, -1] as $hours) {
            DB::table('cart_stock_reservations')->insert([
                'product_id' => $product->id, 'warehouse_id' => $warehouse->id,
                'owner_hash' => hash('sha256', (string) $hours), 'quantity' => 1,
                'expires_at' => now()->addHours($hours), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->listProducts(['product_id' => $product->id])->assertOk()
            ->assertJsonPath('data.0.stock', 10)
            ->assertJsonPath('data.0.available_stock', 7)
            ->assertJsonPath('data.0.available_to_order', true)
            ->assertJsonCount(2, 'data.0.stocks')
            ->assertJsonPath('data.0.stocks.0.warehouse_external_id', 'WH-A')
            ->assertJsonPath('data.0.stocks.0.reserved_quantity', 2)
            ->assertJsonPath('data.0.stocks.0.cart_reserved_quantity', 1)
            ->assertJsonPath('data.0.stocks.0.available_quantity', 7)
            ->assertJsonPath('data.0.stocks.1.quantity', 0);

        $this->assertDatabaseHas('product_warehouse_stocks', ['id' => $stock->id, 'quantity' => 10, 'reserved_quantity' => 2]);
    }
}
