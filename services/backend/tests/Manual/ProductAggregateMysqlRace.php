<?php

use App\Models\Product\{Attribute, Product};
use App\Actions\Product\SyncVariantVariationAttributesAction;
use App\Services\Product\{ProductAggregateVersion, StaleProductAggregate, SellableBundle};
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $e): never {
    fwrite(STDERR, $e::class.': '.$e->getMessage().PHP_EOL);
    exit(1);
});
if (! app()->environment('testing') || DB::connection()->getDriverName() !== 'mysql'
    || DB::connection()->getDatabaseName() !== 'activity_audit_ci') {
    throw new RuntimeException('Требуется изолированная MySQL.');
}
$version = app(ProductAggregateVersion::class);
$wait = static function (array $paths): void {
    $end = microtime(true) + 10;
    while (true) {
        clearstatcache();
        if (count(array_filter($paths, 'is_file')) === count($paths)) {
            return;
        }
        if (microtime(true) > $end) {
            throw new RuntimeException('Таймаут барьера');
        }
        usleep(10000);
    }
};
if (isset($argv[1])) {
    [, $phase, $rootId, $offerId, $expected, $barrier, $index, $dependency, $skuId] = $argv;
    $root = Product::findOrFail((int) $rootId);
    $offer = Product::findOrFail((int) $offerId);
    $connection = DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
    touch($barrier.'.'.$index.'.ready');
    $wait([$barrier.'.go']);
    $outcome = 'COMMITTED';
    $guardMs = null;
    DB::enableQueryLog();
    $start = hrtime(true);
    try {
        DB::transaction(function () use ($version, $root, $offer, $expected, $phase, $dependency, $skuId, $index, $wait, $barrier, &$guardMs): void {
            touch($barrier.'.'.$index.'.txn');
            // Оба независимых соединения уже находятся внутри транзакции.
            $wait([$barrier.'.0.txn', $barrier.'.1.txn']);
            $guardStart = hrtime(true);
            try {
                $version->assertCurrent($root, $offer, $expected, $phase === 'kit' ? [(int) $skuId] : [], $phase === 'kit' ? 'kit' : 'offer');
            } finally {
                $guardMs = round((hrtime(true) - $guardStart) / 1e6, 2);
            }
            usleep(300000);
            if ($phase === 'offer') {
                app(SyncVariantVariationAttributesAction::class)->execute($offer, ['variation_custom_'.$dependency => 'P257 worker '.$index], $root);
            } elseif ($phase === 'kit') {
                app(SellableBundle::class)->saveOfferComposition($offer, [['group_id' => (int) $dependency, 'product_id' => (int) $skuId, 'quantity' => (int) $index + 2]]);
            } else {
                $offer->update(['price' => 1000 + (int) $index * 500]);
            }
        });
    } catch (StaleProductAggregate $error) {
        $outcome = 'STALE';
    }
    echo json_encode(['outcome' => $outcome, 'worker' => (int) $index, 'connection' => (int) $connection,
        'duration_ms' => round((hrtime(true) - $start) / 1e6, 2), 'guard_ms' => $guardMs, 'sql_count' => count(DB::getQueryLog())], JSON_THROW_ON_ERROR).PHP_EOL;
    exit(0);
}

$parallel = static function (string $phase, Product $root, array $offers, int $dependency, int $sku = 0) use ($version, $wait): array {
    $barrier = tempnam(sys_get_temp_dir(), 'p257-');
    if (! $barrier) {
        throw new RuntimeException('Не удалось создать барьер');
    }
    $workers = [];
    try {
        foreach ($offers as $i => $offer) {
            $expected = $version->capture($root, $offer, $phase === 'kit' ? 'kit' : 'offer');
            $worker = new Process([PHP_BINARY, __FILE__, $phase, (string) $root->id, (string) $offer->id,
                $expected, $barrier, (string) $i, (string) $dependency, (string) $sku]);
            $worker->setTimeout(20)->start();
            $workers[] = $worker;
        }
        $wait([$barrier.'.0.ready', $barrier.'.1.ready']);
        touch($barrier.'.go');
        $results = [];
        foreach ($workers as $worker) {
            if ($worker->wait() !== 0) {
                throw new RuntimeException($worker->getErrorOutput());
            }
            $results[] = json_decode(trim($worker->getOutput()), true, flags: JSON_THROW_ON_ERROR);
        }
        if ($results[0]['connection'] === $results[1]['connection']) {
            throw new RuntimeException('Ожидались два независимых соединения MySQL');
        }
        $commits = array_values(array_filter($results, fn ($result) => $result['outcome'] === 'COMMITTED'));
        $stale = array_values(array_filter($results, fn ($result) => $result['outcome'] === 'STALE'));
        if ($phase === 'different' ? count($commits) !== 2 : (count($commits) !== 1 || count($stale) !== 1)) {
            throw new RuntimeException('Неожиданный итог конкурентного сохранения: '.json_encode($results));
        }
        echo 'P257_'.strtoupper($phase).' '.json_encode($results, JSON_THROW_ON_ERROR).PHP_EOL;
        return $commits;
    } finally {
        foreach ($workers as $worker) { $worker->stop(); }
        foreach ([$barrier, $barrier.'.go', $barrier.'.0.ready', $barrier.'.1.ready', $barrier.'.0.txn', $barrier.'.1.txn'] as $path) {
            if (is_file($path)) { unlink($path); }
        }
    }
};

$attr = Attribute::ensureVariantAttribute();
$root = Product::factory()->create(['is_variable' => true]);
$offer = Product::factory()->create(['parent_product_id' => $root->id, 'price' => 3000]);
app(SyncVariantVariationAttributesAction::class)->execute($offer, ['variation_custom_'.$attr->id => 'Исходный'], $root);
$winner = $parallel('offer', $root->fresh(), [$offer->fresh(), $offer->fresh()], $attr->id)[0]['worker'];
if (DB::table('product_product_attributes')->where('product_id', $offer->id)->where('attribute_id', $attr->id)->value('custom_value') !== 'P257 worker '.$winner) {
    throw new RuntimeException('Потеряно изменение ТП');
}

$profile = static function (Product $root, Product $offer, string $scope = 'offer') use ($version): array {
    DB::flushQueryLog();
    DB::enableQueryLog();
    $start = hrtime(true);
    try {
        $version->capture($root, $offer, $scope);
        return ['sql_count' => count(DB::getQueryLog()), 'duration_ms' => round((hrtime(true) - $start) / 1e6, 2)];
    } finally {
        DB::disableQueryLog();
    }
};
$one = $profile($root, $offer);
$sibling = Product::factory()->create(['parent_product_id' => $root->id, 'price' => 4000]);
Product::factory()->count(29)->create(['parent_product_id' => $root->id, 'price' => 5000]);
$many = $profile($root, $offer);
if ($one['sql_count'] !== $many['sql_count']) {
    throw new RuntimeException('Количество запросов зависит от количества соседних ТП');
}
echo 'P257_PROFILE_OFFER '.json_encode(['one' => $one, 'many' => $many], JSON_THROW_ON_ERROR).PHP_EOL;
$parallel('different', $root->fresh(), [$offer->fresh(), $sibling->fresh()], 0);
if ((float) $offer->fresh()->price !== 1000.0 || (float) $sibling->fresh()->price !== 1500.0) {
    throw new RuntimeException('Независимые изменения ТП потеряны');
}

$kit = Product::factory()->create(['is_variable' => true, 'is_sellable_bundle' => true]);
$group = Product::factory()->create(['is_variable' => true]);
$sku = Product::factory()->create(['parent_product_id' => $group->id, 'price' => 1500]);
$kitOffer = Product::factory()->create(['parent_product_id' => $kit->id, 'bundle_price' => 2500]);
$kit->sellableBundleGroups()->attach($group->id);
app(SellableBundle::class)->saveOfferComposition($kitOffer, [['group_id' => $group->id, 'product_id' => $sku->id, 'quantity' => 1]]);
$winner = $parallel('kit', $kit->fresh(), [$kitOffer->fresh(), $kitOffer->fresh()], $group->id, $sku->id)[0]['worker'];
if ((int) $kitOffer->sellableBundleComponents()->sole()->pivot->quantity !== $winner + 2 || (float) $kitOffer->fresh()->price !== 2500.0) {
    throw new RuntimeException('Потеряно изменение комплекта');
}
$one = $profile($kit, $kitOffer, 'kit');
$rows = [['group_id' => $group->id, 'product_id' => $sku->id, 'quantity' => 1]];
for ($i = 0; $i < 9; $i++) {
    $component = Product::factory()->create(['price' => 500]);
    $kit->sellableBundleGroups()->attach($component->id, ['sort_order' => $i + 1]);
    $rows[] = ['group_id' => $component->id, 'product_id' => $component->id, 'quantity' => 1];
}
app(SellableBundle::class)->saveOfferComposition($kitOffer, $rows);
$many = $profile($kit, $kitOffer, 'kit');
if ($one['sql_count'] !== $many['sql_count']) {
    throw new RuntimeException('Количество запросов зависит от числа компонентов комплекта');
}
echo 'P257_PROFILE_KIT '.json_encode(['one' => $one, 'many' => $many], JSON_THROW_ON_ERROR).PHP_EOL;
echo 'P257_MYSQL_RACE_PASS'.PHP_EOL;
