<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Services\Integration\OneCOrdersAccessTokens;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OneCTokenAbilityMigrationTest extends TestCase
{
    public function test_preserves_legacy_product_access_without_widening_new_or_malformed_tokens(): void
    {
        $findToken = static fn (int $id) => DB::table('onec_orders_access_tokens')->find($id);
        $tokens = app(OneCOrdersAccessTokens::class);
        $actor = User::factory()->create();
        $now = now()->startOfSecond();
        $ids = [];
        $shapes = [
            'read' => ['orders:read'],
            'write' => ['orders:status:write'],
            'read-write' => ['orders:status:write', 'orders:read'],
            'unknown' => ['orders:read', 'invalid'],
            'object' => ['scope' => 'orders:read'],
            'duplicate' => ['orders:read', 'orders:read'],
            'expired' => ['orders:read'],
            'revoked' => ['orders:read'],
        ];
        foreach ($shapes as $name => $scopes) {
            $plaintext = 'onec_'.str_pad(dechex(count($ids) + 1), 64, '0', STR_PAD_LEFT);
            $ids[$name] = DB::table('onec_orders_access_tokens')->insertGetId([
                'name' => $name,
                'token_hash' => hash('sha256', $plaintext),
                'token_hint' => substr($plaintext, 0, 12),
                'abilities' => json_encode($scopes, JSON_THROW_ON_ERROR),
                'allowed_ips' => json_encode(['127.0.0.1'], JSON_THROW_ON_ERROR),
                'expires_at' => $name === 'expired' ? $now->copy()->subDay() : null,
                'revoked_at' => $name === 'revoked' ? $now : null,
                'revoked_by' => $name === 'revoked' ? $actor->id : null,
                'last_used_at' => $now->copy()->subMinute(),
                'last_used_ip' => '127.0.0.1',
                'created_by' => $actor->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            if ($name === 'read') {
                $legacyRead = $plaintext;
            }
        }
        $current = $tokens->issue('New read', null, [], $actor->id);
        $explicit = $tokens->issue('New products', null, [], $actor->id, null, ['products:read']);
        $eventBefore = DB::table('onec_orders_access_token_events')->get()->all();
        $readBefore = (array) $findToken($ids['read']);

        $migration = require database_path('migrations/2026_12_21_060000_preserve_product_access_for_existing_onec_tokens.php');
        $migration->up();
        $migration->up();
        $migration->down();
        $migration->up();

        foreach ($shapes as $name => $scopes) {
            if (in_array($name, ['read', 'read-write', 'expired', 'revoked'], true)) {
                $scopes[] = 'products:read';
            }
            $row = $findToken($ids[$name]);
            $this->assertSame($scopes, json_decode($row->abilities, true), $name);
            $this->assertSame(2, (int) $row->ability_version, $name);
        }
        $after = (array) $findToken($ids['read']);
        unset($readBefore['abilities'], $readBefore['ability_version'], $after['abilities'], $after['ability_version']);
        $this->assertSame($readBefore, $after);
        $this->assertEquals($eventBefore, DB::table('onec_orders_access_token_events')->get()->all());
        $this->assertSame(['orders:read'], json_decode($findToken($current['id'])->abilities, true));
        $this->assertSame(['products:read'], json_decode($findToken($explicit['id'])->abilities, true));
        $this->assertNotNull($tokens->authenticate($legacyRead, '127.0.0.1', 'products:read'));
        $this->assertNull($tokens->authenticate($current['token'], '127.0.0.1', 'products:read'));
    }
}
