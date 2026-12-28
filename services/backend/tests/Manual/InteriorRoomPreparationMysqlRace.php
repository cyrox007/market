<?php

use App\Jobs\PrepareInteriorRoom;
use App\Models\InteriorRoomPreparation as Preparation;
use App\Models\Product\Product;
use App\Models\User;
use App\Services\Interior\RoomPreparations;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $e): never {
    fwrite(STDERR, 'INTERIOR_RACE_FAIL '.$e::class.' '.$e->getLine().PHP_EOL);
    exit(1);
});
if (! app()->environment('testing') || DB::connection()->getDriverName() !== 'mysql' || DB::connection()->getDatabaseName() !== 'activity_audit_ci' || (string) config('database.connections.mysql.host') !== '127.0.0.1') {
    throw new RuntimeException('Isolated MySQL CI only.');
}
Http::preventStrayRequests();
Queue::fake();
config(['interior_visualization.enabled' => true]);
function check(bool $ok, string $label): void
{
    if (! $ok) {
        throw new RuntimeException($label);
    }echo 'PASS '.$label.PHP_EOL;
}
function awaitFiles(array $files): void
{
    $until = microtime(true) + 10;
    do {
        clearstatcache();
        if (count(array_filter($files, 'is_file')) === count($files)) {
            return;
        }usleep(10000);
    } while (microtime(true) < $until);
    throw new RuntimeException('Barrier timeout.');
}
function disks(string $dir): void
{
    config(['filesystems.disks.local.root' => $dir.'/private', 'filesystems.disks.public.root' => $dir.'/public']);
}
if (isset($argv[1])) {
    [, $phase,$dir,$barrier,$index] = $argv;
    disks($dir);
    $fixture = json_decode(file_get_contents($dir.'/fixture.json'), true, 512, JSON_THROW_ON_ERROR);
    touch($barrier.'.'.$index.'.ready');
    awaitFiles([$barrier.'.go']);
    $service = app(RoomPreparations::class);
    if (in_array($phase, ['duplicate', 'quota'], true)) {
        $bytes = file_get_contents($dir.'/room.jpg');
        $key = $phase === 'duplicate' ? 'synthetic-race-key' : 'synthetic-quota-key-'.$index;
        try {
            $row = $service->create($fixture['owner'], $key, $fixture['selection'], ['bytes' => $bytes, 'sha256' => hash('sha256', $bytes), 'width' => 320, 'height' => 300]);
            $out = 'created:'.$row->id;
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            if ($phase !== 'quota' || $e->getStatusCode() !== 429) {
                throw $e;
            }$out = 'quota';
        }
        file_put_contents($barrier.'.'.$index.'.result', $out.'|'.Queue::pushed(PrepareInteriorRoom::class)->count());
    } elseif ($phase === 'cancel') {
        $id = $fixture['id'];
        if ($index === '0') {
            $service->prepare($id);
        } else {
            if (! $service->cancel($fixture['owner'], $id)) {
                throw new RuntimeException('Cancel failed.');
            }
        }
    } else {
        throw new RuntimeException('Unknown phase.');
    }
    exit(0);
}
function race(string $phase, string $dir): array
{
    $barrier = $dir.'/barrier-'.$phase;
    $workers = [];
    try {
        foreach ([0, 1] as $i) {
            $p = new Process([PHP_BINARY, __FILE__, $phase, $dir, $barrier, (string) $i]);
            $p->setTimeout(20)->start();
            $workers[] = $p;
        }
        awaitFiles([$barrier.'.0.ready', $barrier.'.1.ready']);
        touch($barrier.'.go');
        foreach ($workers as $p) {
            $p->wait();
            if (! $p->isSuccessful()) {
                throw new RuntimeException('Worker failed.');
            }
        }

        return array_map(fn ($i) => is_file($barrier.'.'.$i.'.result') ? file_get_contents($barrier.'.'.$i.'.result') : '', [0, 1]);
    } finally {
        foreach ($workers as $p) {
            if ($p->isRunning()) {
                $p->stop();
            }
        }
    }
}
$dir = sys_get_temp_dir().'/interior-race-'.bin2hex(random_bytes(8));
mkdir($dir, 0700);
disks($dir);
$owner = User::factory()->create();
try {
    $img = imagecreatetruecolor(320, 300);
    ob_start();
    imagejpeg($img);
    $bytes = ob_get_clean();
    file_put_contents($dir.'/room.jpg', $bytes);
    $sku = Product::factory()->create();
    $media = $sku->media()->create(['collection_name' => 'images', 'name' => 'Fixture', 'file_name' => 'fixture.jpg', 'mime_type' => 'image/jpeg', 'disk' => 'public', 'conversions_disk' => 'public', 'size' => strlen($bytes), 'manipulations' => [], 'custom_properties' => [], 'generated_conversions' => [], 'responsive_images' => []]);
    Storage::disk('public')->put($media->getPathRelativeToRoot(), $bytes);
    $selection = ['product_id' => $sku->id, 'media_id' => $media->id, 'reference_sha256' => hash('sha256', $bytes), 'consent_version' => 'room-preparation-pilot-v1'];
    $fixture = ['owner' => $owner->id, 'selection' => $selection];
    file_put_contents($dir.'/fixture.json', json_encode($fixture));
    $results = race('duplicate', $dir);
    $first = Preparation::where('user_id', $owner->id)->sole();
    check(array_sum(array_map(fn ($v) => (int) explode('|', $v)[1], $results)) === 1 && str_starts_with($results[0], 'created:'.$first->id.'|') && str_starts_with($results[1], 'created:'.$first->id.'|') && Storage::disk('local')->exists($first->privatePath()), 'two independent same-key uploads one row/file/job');
    $second = app(RoomPreparations::class)->create($owner->id, 'synthetic-second-key', $selection, ['bytes' => $bytes, 'sha256' => hash('sha256', $bytes), 'width' => 320, 'height' => 300]);
    $results = race('quota', $dir);
    check(count(array_filter($results, fn ($v) => str_starts_with($v, 'quota|'))) === 1 && Preparation::where('user_id', $owner->id)->count() === 3, 'two independent uploads last quota slot');
    $fixture['id'] = $first->id;
    file_put_contents($dir.'/fixture.json', json_encode($fixture));
    race('cancel', $dir);
    app(RoomPreparations::class)->prepare($first->id);
    check($first->fresh()->status === 'cancelled' && ! Storage::disk('local')->exists($first->privatePath()), 'cancel and worker serialized; retry cannot resurrect photo');
    echo 'INTERIOR_PREPARATION_MYSQL_RACE_PASS'.PHP_EOL;
} finally {
    foreach (Preparation::where('user_id', $owner->id)->get() as $row) {
        app(RoomPreparations::class)->cancel($owner->id,$row->id);
        $row->delete();
    }
    // Only the unique local CI fixture directory, never a project/production path.
    (new \Illuminate\Filesystem\Filesystem)->deleteDirectory($dir);
}
