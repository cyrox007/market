<?php

namespace Tests\Manual;

use App\Models\Inventory\Warehouse;
use App\Models\Payment\PaymentMethod;
use App\Models\Pricing\PrivatePriceLink;
use App\Models\Product\Product;
use App\Services\Product\SellableBundle;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/** Real overlapping transactions with a second MySQL connection. Run only on fresh isolated CI data. */
final class CheckoutPriceRaceMysqlTest extends TestCase
{
    public function test_manager_revocation_after_precheck_is_seen_by_locked_bundle_reprice(): void
    {
        $reader = DB::connection();
        $legacyProfile = $reader->getDatabaseName() === 'market_timestamp_ci'
            && in_array(getenv('MARKET_MYSQL57_EXPLICIT_DEFAULTS'), ['0', '1'], true);
        if (getenv('CI') !== 'true' || ! app()->environment('testing') || $reader->getDriverName() !== 'mysql'
            || ($reader->getDatabaseName() !== 'activity_audit_ci' && ! $legacyProfile) || (string) $reader->getConfig('host') !== '127.0.0.1'
            || $reader->transactionLevel() !== 0 || ! empty($reader->getConfig('url'))) {
            throw new \RuntimeException('Expected freshly migrated isolated MySQL CI checkout race profile.');
        }
        if ($legacyProfile) {
            $this->assertStringStartsWith('5.7.44', (string) DB::selectOne('SELECT VERSION() AS version')->version);
            $this->assertSame((int) getenv('MARKET_MYSQL57_EXPLICIT_DEFAULTS'), (int) DB::selectOne('SELECT @@explicit_defaults_for_timestamp AS mode')->mode);
        }
        $this->assertSame('REPEATABLE-READ', strtoupper((string) DB::selectOne('SELECT @@transaction_isolation AS isolation_level')->isolation_level));
        $this->assertSame(0, DB::table('orders')->count());
        Queue::fake();
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            $id = basename(parse_url($request->url(), PHP_URL_PATH));
            $region = ['kind' => 'region', 'externalId' => 'race-test-region', 'name' => 'Тестовая область'];
            if ($request->method() !== 'GET' || ! in_array($id, ['race-test-region', 'race-test-house'], true)) {
                throw new \RuntimeException('Unexpected request in isolated MySQL checkout race');
            }
            $target = $id === 'race-test-region' ? $region : ['kind' => 'building', 'externalId' => $id, 'name' => '1'];
            return Http::response(['target' => $target, 'path' => [$region, ['kind' => 'locality', 'externalId' => 'race-city', 'name' => 'Тестовый город']], 'label' => 'Тестовый адрес']);
        });
        $root = Product::factory()->create(['name' => 'Synthetic kit', 'is_variable' => true, 'is_sellable_bundle' => true, 'price' => 0, 'stock' => 0]);
        $groups = [Product::factory()->create(['is_variable' => true]), Product::factory()->create(['is_variable' => true])];
        $root->sellableBundleGroups()->attach([$groups[0]->id => ['sort_order' => 0], $groups[1]->id => ['sort_order' => 1]]);
        $virtual = Product::factory()->create(['name' => 'Synthetic selected kit', 'parent_product_id' => $root->id, 'price' => 0, 'stock' => 0]);
        $wardrobe = Product::factory()->create(['name' => 'Synthetic wardrobe', 'parent_product_id' => $groups[0]->id, 'price' => 19890, 'stock' => 10]);
        $mezzanine = Product::factory()->create(['name' => 'Synthetic mezzanine', 'parent_product_id' => $groups[1]->id, 'price' => 5950, 'stock' => 10]);
        app(SellableBundle::class)->saveOfferComposition($virtual, [
            ['group_id' => $groups[0]->id, 'product_id' => $wardrobe->id, 'quantity' => 1],
            ['group_id' => $groups[1]->id, 'product_id' => $mezzanine->id, 'quantity' => 1],
        ]);
        $warehouse = Warehouse::create(['name' => 'Synthetic warehouse', 'is_active' => true]);
        foreach ([$wardrobe, $mezzanine] as $part) { $warehouse->productStocks()->create(['product_id' => $part->id, 'quantity' => 10]); }
        $warehouse->deliveryProfiles()->create(['name' => 'Synthetic delivery', 'coverage_type' => 'locations', 'directory_territories' => [['region_id' => 'race-test-region']], 'base_price' => 3100, 'service_tariffs' => []]);
        PaymentMethod::updateOrCreate(['code' => 'cash'], ['name' => 'Synthetic cash', 'gateway' => 'manual', 'is_active' => true, 'is_enabled' => true]);
        $offer = PrivatePriceLink::create(['name' => 'Synthetic private kit', 'product_id' => $virtual->id, 'price' => 19230, 'expires_at' => now()->addDay()]);
        $this->postJson('/api/v1/private-offers/activate', ['token' => $offer->rotateToken()])->assertOk();
        $this->withHeader('X-Private-Price-Context', (string) $offer->id);
        $prepare = $this->postJson('/api/v1/orders/one-click', ['bundle_id' => $root->id, 'primary_sku_id' => $virtual->id, 'quantity' => 1])->assertOk()->assertJsonPath('subtotal', 19230);
        $body = ['items' => $prepare->json('items'), 'bundle_id' => $root->id, 'primary_sku_id' => $virtual->id, 'bundle_quantity' => 1,
            'directory_external_id' => 'race-test-house', 'delivery_type' => 'delivery', 'warehouse_id' => $warehouse->id,
            'payment_method' => 'cash', 'contact_name' => 'Тест', 'contact_phone' => '+79001234567', 'contact_email' => 'test@example.test', 'accept_offer' => true, 'accept_personal_data' => true];

        // The reader is inside checkout's outer REPEATABLE READ transaction; it has
        // already seen the original offer and calculated delivery. The independent
        // writer commits after that view was established and before controller reprice.
        config(['database.connections.checkout_race_writer' => config('database.connections.mysql')]);
        $writer = DB::connection('checkout_race_writer');
        $this->assertNotSame($reader->getPdo(), $writer->getPdo());
        $hit = false; $lockingRead = false;
        app('events')->listen(TransactionBeginning::class, function (TransactionBeginning $event) use (&$hit, $reader, $writer, $offer): void {
            if (! $hit && $event->connection === $reader && $reader->transactionLevel() === 2) {
                $hit = true;
                $writer->transaction(function () use ($writer, $offer): void {
                    $affected = $writer->table('private_price_links')->where('id', $offer->id)->update(['is_active' => false]);
                    if ($affected !== 1) { throw new \RuntimeException('Synthetic writer did not revoke exactly one offer'); }
                });
                $this->assertSame(0, $writer->transactionLevel());
            }
        });
        DB::listen(static function (QueryExecuted $event) use (&$hit, &$lockingRead, $reader): void {
            if ($hit && $event->connection === $reader && $reader->transactionLevel() > 0) {
                $query = strtolower($event->sql);
                if (str_contains($query, 'private_price_links') && str_contains($query, 'for update')) { $lockingRead = true; }
            }
        });
        try {
            $oldSignature = $prepare->json('pricing_signature');
            $this->assertIsString($oldSignature);
            $this->assertSame(64, strlen($oldSignature));
            $response = $this->withHeader('Idempotency-Key', 'r01-mysql-race-checkout')->postJson('/api/v1/orders', $body + ['expected_subtotal' => 19230, 'expected_pricing_signature' => $oldSignature, 'expected_fulfillment_cost' => 3100])
                ->assertConflict()->assertJsonPath('code', 'price_changed')->assertJsonPath('subtotal', 25840);
            $this->assertTrue($hit, 'Second connection must revoke at the controller savepoint.');
            $this->assertTrue($lockingRead, 'Reprice must use a MySQL current read for the offer.');
            $this->assertNotSame($oldSignature, $response->json('pricing_signature'));
            $this->assertFalse($offer->fresh()->is_active);
            $this->assertDatabaseCount('orders', 0);
            $this->assertDatabaseCount('order_items', 0);
            $this->assertDatabaseCount('checkout_attempts', 0);
            $this->assertDatabaseCount('staff_notification_events', 0);
            foreach ($warehouse->productStocks()->get() as $stock) { $this->assertEquals(0, $stock->reserved_quantity); }
            // Exactly one explicitly confirmed retry, with the freshly recomputed ordinary price.
            $this->postJson('/api/v1/orders', $body + ['expected_subtotal' => 25840, 'expected_pricing_signature' => $response->json('pricing_signature'), 'expected_fulfillment_cost' => 3100])
                ->assertCreated()->assertJsonPath('order.subtotal', 25840)->assertJsonPath('order.total', 28940);
            $this->assertDatabaseCount('orders', 1);

            // A plain SKU price edit races the checkout after the first consistent
            // read too: the fresh locked base must not use that historical view.
            $ordinary = Product::factory()->create(['name' => 'Synthetic ordinary race', 'price' => 1500, 'stock' => 10]);
            $stock = $warehouse->productStocks()->create(['product_id' => $ordinary->id, 'quantity' => 10]);
            $this->withHeader('X-Private-Price-Context', '');
            $plain = $this->postJson('/api/v1/orders/one-click', ['product_id' => $ordinary->id, 'quantity' => 1])->assertOk()->assertJsonPath('subtotal', 1500);
            $plainBody = [...$body, 'items' => $plain->json('items')];
            unset($plainBody['bundle_id'], $plainBody['primary_sku_id'], $plainBody['bundle_quantity']);
            $ordinaryHit = false;
            app('events')->listen(TransactionBeginning::class, function (TransactionBeginning $event) use (&$ordinaryHit, $reader, $writer, $ordinary): void {
                if (! $ordinaryHit && $event->connection === $reader && $reader->transactionLevel() === 2) {
                    $ordinaryHit = true;
                    $writer->transaction(function () use ($writer, $ordinary): void {
                        if ($writer->table('products')->where('id', $ordinary->id)->update(['price' => 1800]) !== 1) {
                            throw new \RuntimeException('Expected exactly one synthetic price update');
                        }
                    });
                }
            });
            $this->withHeader('Idempotency-Key', 'r01-ordinary-mysql-race')->postJson('/api/v1/orders', $plainBody + [
                'expected_subtotal' => 1500, 'expected_pricing_signature' => $plain->json('pricing_signature'), 'expected_fulfillment_cost' => 3100,
            ])->assertConflict()->assertJsonPath('code', 'price_changed')->assertJsonPath('subtotal', 1800);
            $this->assertTrue($ordinaryHit);
            $this->assertDatabaseCount('orders', 1);
            $this->assertEquals(0, $stock->fresh()->reserved_quantity);

            // Actual automatic reconciliation writes both the SKU and its physical stock
            // after the preliminary quote, before final locked price/reservation checks.
            $synced = Product::factory()->create(['name' => 'Synthetic 1C race', 'price' => 1500, 'stock' => 10, 'external_id' => 'synthetic-race-1c']);
            $warehouse->update(['external_id' => 'synthetic-race-warehouse']);
            $syncedStock = $warehouse->productStocks()->create(['product_id' => $synced->id, 'quantity' => 10]);
            $quote = $this->postJson('/api/v1/orders/one-click', ['product_id' => $synced->id, 'quantity' => 1])->assertOk()->assertJsonPath('subtotal', 1500);
            $syncBody = [...$plainBody, 'items' => $quote->json('items')];
            $syncHit = false; $stockLockedEarly = false; $stockLockedFinal = false;
            $attemptsBefore = DB::table('checkout_attempts')->count();
            DB::listen(static function (QueryExecuted $event) use (&$syncHit, &$stockLockedEarly, &$stockLockedFinal, $reader): void {
                if ($event->connection === $reader && $reader->transactionLevel() > 0
                    && str_contains(strtolower($event->sql), 'product_warehouse_stocks') && str_contains(strtolower($event->sql), 'for update')) {
                    if ($syncHit) { $stockLockedFinal = true; } else { $stockLockedEarly = true; }
                }
            });
            app('events')->listen(TransactionBeginning::class, function (TransactionBeginning $event) use (&$syncHit, $reader, $writer, $synced): void {
                if (! $syncHit && $event->connection === $reader && $reader->transactionLevel() === 2) {
                    $syncHit = true;
                    $previous = DB::getDefaultConnection();
                    try {
                        DB::setDefaultConnection('checkout_race_writer');
                        $applied = app(\App\Actions\Inventory\Sync\ApplyOneCStockSnapshotAction::class)->execute(
                            Product::findOrFail($synced->id), [['stockId'=>'synthetic-race-warehouse','count'=>8]],
                            'synthetic-race-1c', '1800.00', true
                        );
                        $this->assertSame('changed', $applied['price_result']);
                        $this->assertSame(1, $applied['changed_stock_rows']);
                        $this->assertSame(0, $writer->transactionLevel());
                    } finally { DB::setDefaultConnection($previous); }
                }
            });
            $changed = $this->withHeader('Idempotency-Key', 'r01-1c-mysql-race')->postJson('/api/v1/orders', $syncBody + [
                'expected_subtotal' => 1500, 'expected_pricing_signature' => $quote->json('pricing_signature'), 'expected_fulfillment_cost' => 3100,
            ])->assertConflict()->assertJsonPath('code', 'price_changed')->assertJsonPath('subtotal', 1800);
            $this->assertTrue($syncHit);
            $this->assertFalse($stockLockedEarly, 'Preflight must not lock stock before SKU repricing.');
            $this->assertEquals(1800, $synced->fresh()->price);
            $this->assertEquals(8, $syncedStock->fresh()->quantity);
            $this->assertEquals(0, $syncedStock->fresh()->reserved_quantity);
            $this->assertDatabaseCount('orders', 1);
            $this->assertSame($attemptsBefore, DB::table('checkout_attempts')->count());
            $this->withHeader('Idempotency-Key', 'r01-1c-mysql-confirmed')->postJson('/api/v1/orders', $syncBody + [
                'expected_subtotal' => 1800, 'expected_pricing_signature' => $changed->json('pricing_signature'), 'expected_fulfillment_cost' => 3100,
            ])->assertCreated()->assertJsonPath('order.subtotal', 1800);
            $this->assertTrue($stockLockedFinal, 'Final reservation must perform a current locking read.');
            $this->assertDatabaseCount('orders', 2);
            $this->assertEquals(8, $syncedStock->fresh()->quantity);
            $this->assertEquals(1, $syncedStock->fresh()->reserved_quantity);
        } finally {
            DB::purge('checkout_race_writer');
        }
    }
}
