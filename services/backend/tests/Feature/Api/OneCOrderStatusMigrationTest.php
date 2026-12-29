<?php

namespace Tests\Feature\Api;

use App\Models\Order\Order;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class OneCOrderStatusMigrationTest extends TestCase
{
    public function test_second_flag_migration_preserves_first_and_quarantines_legacy_ack(): void
    {
        $accepted = Order::factory()->create(['status' => 'assembling']);
        $pending = Order::factory()->create(['status' => 'assembling']);
        DB::table('orders')->where('id', $accepted->id)->update(['exported_to_1c' => true]);
        $before = DB::table('orders')->whereIn('id', [$accepted->id, $pending->id])->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $migration = require database_path('migrations/2026_12_29_180000_add_payment_exported_to_1c_to_orders.php');
        $migration->down();
        $migration->up();
        $this->assertTrue($accepted->fresh()->exported_to_1c);
        $this->assertNull($accepted->fresh()->payment_exported_to_1c);
        $this->assertFalse($pending->fresh()->payment_exported_to_1c);
        $after = DB::table('orders')->whereIn('id', [$accepted->id, $pending->id])->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        foreach ($before as $i => $row) {
            unset($row['payment_exported_to_1c'], $after[$i]['payment_exported_to_1c']);
            $this->assertSame($row, $after[$i]);
        }
        $this->assertFalse(Order::factory()->create()->fresh()->payment_exported_to_1c);
    }

    public function test_export_flag_migration_preserves_historical_order_and_defaults_to_false(): void
    {
        $order = Order::factory()->create(['status' => 'assembling', 'integration_sent_at' => now()->subHour()]);
        DB::table('orders')->where('id', $order->id)->update(['exported_to_1c' => true]);
        $before = (array) DB::table('orders')->where('id', $order->id)->first();
        $migration = require database_path('migrations/2026_12_24_140000_add_exported_to_1c_to_orders.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('orders', 'exported_to_1c'));
        $migration->up();
        $after = (array) DB::table('orders')->where('id', $order->id)->first();
        $this->assertFalse((bool) $after['exported_to_1c']);
        unset($before['exported_to_1c'], $after['exported_to_1c']);
        $this->assertSame($before, $after);
        $this->assertFalse(Order::factory()->create()->fresh()->exported_to_1c);
    }

    public function test_repairs_partial_table_without_losing_receipts_and_can_run_twice(): void
    {
        $name = 'onec_order_status_update_events';
        Schema::drop($name);
        // What MySQL leaves after the original BIGINT foreign key fails:
        // all columns exist, subsequent keys and indexes have not been added.
        Schema::create($name, function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_id');
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('token_id')->nullable();
            $table->char('payload_hash', 64);
            $table->string('previous_status', 40);
            $table->string('applied_status', 40);
            $table->string('source_ip', 45)->nullable();
            $table->timestamps();
        });
        $order = Order::factory()->create();
        $event = (string) Str::uuid();
        DB::table($name)->insert([
            'event_id' => $event, 'order_id' => $order->id,
            'payload_hash' => str_repeat('a', 64),
            'previous_status' => 'assembling', 'applied_status' => 'assembled',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $migration = require database_path('migrations/2026_11_23_210000_create_onec_order_status_update_events.php');
        $migration->up();
        $migration->up();

        $this->assertDatabaseHas($name, ['event_id' => $event, 'order_id' => $order->id]);
        $keys = collect(Schema::getForeignKeys($name));
        $this->assertTrue($keys->contains(fn ($key) => $key['columns'] === ['order_id'] && $key['foreign_table'] === 'orders'));
        $this->assertTrue($keys->contains(fn ($key) => $key['columns'] === ['token_id'] && $key['on_delete'] === 'set null'));
        $this->assertTrue(collect(Schema::getIndexes($name))->contains(fn ($index) => $index['columns'] === ['event_id'] && $index['unique']));
        if (DB::getDriverName() === 'mysql') {
            $this->assertSame('int', Schema::getColumnType($name, 'order_id'));
        }

        // The restored foreign key must enforce the original cascade behavior.
        $order->delete();
        $this->assertDatabaseMissing($name, ['event_id' => $event]);
    }
}
