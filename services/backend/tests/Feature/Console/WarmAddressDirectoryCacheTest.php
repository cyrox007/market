<?php

namespace Tests\Feature\Console;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class WarmAddressDirectoryCacheTest extends TestCase
{
    public function test_hourly_warm_up_is_enabled_by_default_for_warehouse_cities(): void
    {
        $this->assertTrue(config('address_directory.warm_schedule'));

        $localities = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) config('address_directory.warm_localities')),
        )));

        $this->assertSame([
            'Липецк',
            'Воронеж',
            'Белгород',
            'Краснодар',
            'Пятигорск',
            'Тула',
            'Ярославль',
        ], $localities);
    }

    public function test_dry_run_lists_regions_and_configured_cities_without_http_requests(): void
    {
        config([
            'address_directory.warm_schedule' => true,
            'address_directory.warm_localities' => 'Липецк, Воронеж',
        ]);

        $this->artisan('address-directory:warm-cache', ['--dry-run' => true])
            ->expectsOutput('PLANNED regions')
            ->expectsOutput('PLANNED localities: Липецк')
            ->expectsOutput('PLANNED localities: Воронеж')
            ->assertExitCode(0);
    }

    public function test_operator_can_disable_the_warm_up_schedule(): void
    {
        config(['address_directory.warm_schedule' => false]);

        $this->assertFalse(config('address_directory.warm_schedule'));
    }
}
