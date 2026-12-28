<?php

namespace Tests\Feature\Api;

use App\Jobs\PrepareInteriorRoom;
use App\Models\InteriorRoomPreparation as Preparation;
use App\Models\Product\Product;
use App\Models\User;
use App\Services\Interior\RoomPreparations;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InteriorPreparationTest extends TestCase
{
    private const API = '/api/v1/interior-preparations';

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Queue::fake();
        Storage::fake('public');
        Storage::fake('local');
    }

    public function test_default_off_and_authentication(): void
    {
        $this->getJson(self::API.'/availability')->assertUnauthorized();
        $owner = User::factory()->create();
        $this->actingAs($owner)->getJson(self::API.'/availability')->assertOk()->assertJsonPath('generation', 'disabled')->assertJsonPath('preparation_enabled', false);
        $this->actingAs($owner)->postJson(self::API, [])->assertNotFound();
        self::assertSame(0, Preparation::count());
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_owner_http_upload_normalizes_exif_idempotently_and_worker_never_generates(): void
    {
        config(['interior_visualization.enabled' => true]);
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $selection = $this->reference();
        $jpeg = $this->jpegWithExif();
        $first = $this->upload($owner, $selection, $jpeg)->assertAccepted()->assertJsonPath('status', 'queued')
            ->assertJsonPath('room.width', 300)->assertJsonPath('room.height', 320)->assertJsonPath('generation', 'unconfigured')->assertJsonPath('generated', false);
        $id = $first->json('id');
        $row = Preparation::findOrFail($id);
        self::assertSame('room-preparation-pilot-v1', $row->consent_version);
        $stored = Storage::disk('local')->get($row->privatePath());
        self::assertStringNotContainsString('SYNTHETIC_GPS_COMMENT', $stored);
        self::assertStringNotContainsString('Exif', $stored);
        self::assertSame($row->room_sha256, hash('sha256', $stored));
        Storage::disk('public')->assertMissing($row->privatePath());
        $first->assertJsonMissingPath('user_id')->assertJsonMissingPath('path')->assertJsonMissingPath('room_sha256');
        $this->upload($owner, $selection, $jpeg)->assertAccepted()->assertJsonPath('id', $id);
        Queue::assertPushed(PrepareInteriorRoom::class, 1);
        $this->upload($owner, $selection, $this->jpeg(330, 300))->assertConflict();
        foreach (['', '/photo'] as $suffix) {
            $this->actingAs($other)->getJson(self::API.'/'.$id.$suffix)->assertNotFound();
        }
        $this->actingAs($other)->deleteJson(self::API.'/'.$id)->assertNotFound();
        $service = app(RoomPreparations::class);
        $job = new PrepareInteriorRoom($id);
        $job->handle($service);
        $job->handle($service);
        $this->actingAs($owner)->getJson(self::API.'/'.$id)->assertOk()->assertJsonPath('status', 'prepared')->assertJsonPath('generated', false);
        $preview = $this->actingAs($owner)->get(self::API.'/'.$id.'/photo', ['Accept' => 'application/json'])->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        self::assertSame($stored, $preview->getContent());
        self::assertStringContainsString('no-store', $preview->headers->get('Cache-Control'));
        $this->actingAs($owner)->deleteJson(self::API.'/'.$id)->assertNoContent();
        Storage::disk('local')->assertMissing($row->privatePath());
        $job->handle($service);
        self::assertSame('cancelled', $row->fresh()->status);
        $this->actingAs($owner)->getJson(self::API.'/'.$id.'/photo')->assertNotFound();
        $this->upload($owner, $selection, $jpeg)->assertGone();
        Http::assertNothingSent();
    }

    public function test_invalid_files_consent_and_stale_catalogue_reference_are_rejected_without_storage_or_jobs(): void
    {
        config(['interior_visualization.enabled' => true]);
        $owner = User::factory()->create();
        $selection = $this->reference();
        $this->upload($owner, array_replace($selection, ['consent' => false]), $this->jpeg())->assertUnprocessable();
        $this->upload($owner, array_replace($selection, ['reference_sha256' => str_repeat('a', 64)]), $this->jpeg())->assertUnprocessable();
        $this->upload($owner, $selection, '<svg xmlns="http://www.w3.org/2000/svg"/>')->assertUnprocessable();
        $this->upload($owner, $selection, $this->jpeg(64, 64))->assertUnprocessable();
        $this->upload($owner, $selection, substr($this->jpeg(), 0, 200))->assertUnprocessable();
        self::assertSame(0, Preparation::count());
        self::assertSame([], Storage::disk('local')->allFiles('interior-room'));
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_expiration_account_deletion_reference_change_and_lost_dispatch_recovery(): void
    {
        config(['interior_visualization.enabled' => true]);
        $owner = User::factory()->create();
        $selection = $this->reference();
        $id = $this->upload($owner, $selection, $this->jpeg())->assertAccepted()->json('id');
        $row = Preparation::findOrFail($id);
        $media = Product::findOrFail($selection['product_id'])->getFirstMedia('images');
        Storage::disk('public')->put($media->getPathRelativeToRoot(), $this->jpeg(340, 300));
        $service = app(RoomPreparations::class);
        $service->prepare($id);
        $this->actingAs($owner)->getJson(self::API.'/'.$id)->assertJsonPath('failure_code', 'reference_changed');
        $this->travel(25)->hours();
        $this->actingAs($owner)->getJson(self::API.'/'.$id.'/photo')->assertNotFound();
        config(['interior_visualization.enabled' => false]);
        self::assertSame(1, $service->prune());
        Storage::disk('local')->assertMissing($row->privatePath());
        self::assertNull(Preparation::find($id));
        config(['interior_visualization.enabled' => true]);
        $selection = $this->reference();
        $next = $this->upload($owner, $selection, $this->jpeg(), 'abcdefghijklmnop-2')->assertAccepted()->json('id');
        $r = Preparation::findOrFail($next);
        $this->travel(6)->minutes();
        $service->dispatchPending();
        $service->dispatchPending();
        self::assertSame(2, $r->fresh()->dispatch_attempts);
        $this->travel(6)->minutes();
        $service->dispatchPending();
        self::assertSame(3, $r->fresh()->dispatch_attempts);
        $this->travel(6)->minutes();
        $service->dispatchPending();
        self::assertSame('queue_unavailable', $r->fresh()->failure_code);
        // Account deletion via FK must not make its photo orphaned forever.
        \Illuminate\Support\Facades\DB::table('users')->where('id', $owner->id)->delete();
        self::assertNull($r->fresh()->user_id);
        self::assertSame(1, $service->prune());
        Storage::disk('local')->assertMissing($r->privatePath());
        Http::assertNothingSent();
    }

    public function test_owner_quota_and_real_csrf_middleware(): void
    {
        config(['interior_visualization.enabled' => true]);
        $owner = User::factory()->create();
        $selection = $this->reference();
        // Force actual Laravel CSRF validation instead of its normal testing bypass.
        $this->app->bind(ValidateCsrfToken::class, fn ($app) => new class($app, $app['encrypter']) extends ValidateCsrfToken
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
        $this->withSession(['_token' => 'synthetic-csrf-token']);
        $this->upload($owner, $selection, $this->jpeg())->assertStatus(419);
        $this->withHeader('X-CSRF-TOKEN', 'synthetic-csrf-token');
        for ($i = 0; $i < 3; $i++) {
            $this->upload($owner, $selection, $this->jpeg(), 'abcdefghijklmnop-'.$i)->assertAccepted();
        }
        $this->upload($owner, $selection, $this->jpeg(), 'abcdefghijklmnop-4')->assertTooManyRequests();
        self::assertSame(3, Preparation::count());
        Queue::assertPushed(PrepareInteriorRoom::class, 3);
        Http::assertNothingSent();
    }

    public function test_failed_file_deletion_revokes_access_and_retries_cleanup(): void
    {
        config(['interior_visualization.enabled' => true]);
        $owner = User::factory()->create();
        $selection = $this->reference();
        $id = $this->upload($owner, $selection, $this->jpeg())->assertAccepted()->json('id');
        $row = Preparation::findOrFail($id);
        $disk = Storage::disk('local');
        $failing = \Mockery::mock($disk)->makePartial();
        $failing->shouldReceive('delete')->once()->andReturn(false);
        Storage::set('local', $failing);
        $this->actingAs($owner)->deleteJson(self::API.'/'.$id)->assertAccepted()->assertJsonPath('cleanup_pending', true);
        $disk->assertExists($row->privatePath());
        $this->actingAs($owner)->getJson(self::API.'/'.$id.'/photo')->assertNotFound();
        Storage::set('local', $disk);
        self::assertSame(1, app(RoomPreparations::class)->prune());
        $disk->assertMissing($row->privatePath());
        self::assertFalse($row->fresh()->cleanup_pending);
        self::assertSame('cancelled', $row->fresh()->status);
    }

    public function test_all_exif_orientations_preserve_visual_top_left_and_strip_metadata(): void
    {
        $img = imagecreatetruecolor(320, 300);
        foreach ([[0, 0, 159, 149, 255, 0, 0], [160, 0, 319, 149, 0, 255, 0], [0, 150, 159, 299, 0, 0, 255], [160, 150, 319, 299, 255, 255, 0]] as [$x1,$y1,$x2,$y2,$r,$g,$b]) {
            imagefilledrectangle($img, $x1, $y1, $x2, $y2, imagecolorallocate($img, $r, $g, $b));
        }
        ob_start();
        imagejpeg($img, null, 95);
        $original = ob_get_clean();
        $expected = [[255, 0, 0], [0, 255, 0], [255, 255, 0], [0, 0, 255], [255, 0, 0], [0, 0, 255], [255, 255, 0], [0, 255, 0]];
        foreach ($expected as $index => $color) {
            $orientation = $index + 1;
            $tiff = "II\x2a\x00\x08\x00\x00\x00\x01\x00\x12\x01\x03\x00\x01\x00\x00\x00".chr($orientation)."\x00\x00\x00\x00\x00\x00\x00";
            $exif = "Exif\0\0".$tiff;
            $bytes = "\xff\xd8\xff\xe1".pack('n', strlen($exif) + 2).$exif.substr($original, 2);
            $photo = app(\App\Services\Interior\RoomPhoto::class)->normalize(UploadedFile::fake()->createWithContent('fixture.jpg', $bytes));
            $normalized = imagecreatefromstring($photo['bytes']);
            $pixel = imagecolorat($normalized, 20, 20);
            $observed = [($pixel >> 16) & 255, ($pixel >> 8) & 255, $pixel & 255];
            foreach ($color as $channel => $value) {
                self::assertLessThan(12, abs($value - $observed[$channel]), 'orientation '.$orientation);
            }
            self::assertStringNotContainsString('Exif', $photo['bytes']);
        }
    }

    public function test_bounded_input_rejects_excessive_pixels_size_and_extreme_aspect(): void
    {
        $image = imagecreatetruecolor(320, 300);
        ob_start();
        imagepng($image);
        $png = ob_get_clean();
        $huge = substr_replace($png, pack('NN', 5000, 5000), 16, 8);
        $extreme = substr_replace($png, pack('NN', 8192, 256), 16, 8);
        foreach ([$huge, $extreme, str_repeat('x', 8 * 1024 * 1024 + 1)] as $bytes) {
            try {
                app(\App\Services\Interior\RoomPhoto::class)->normalize(UploadedFile::fake()->createWithContent('fixture.png', $bytes));
                self::fail('Unbounded input accepted.');
            } catch (\Illuminate\Validation\ValidationException $e) {
                self::assertArrayHasKey('photo', $e->errors());
            }
        }
        self::assertSame([], Storage::disk('local')->allFiles('interior-room'));
    }

    public function test_owner_can_restore_only_projects_of_exact_sku_and_delete_after_pilot_disabled(): void
    {
        config(['interior_visualization.enabled' => true]);
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $selection = $this->reference();
        $otherSelection = $this->reference();
        $id = $this->upload($owner, $selection, $this->jpeg())->assertAccepted()->json('id');
        $this->upload($owner, $otherSelection, $this->jpeg(), 'abcdefghijklmnop-2')->assertAccepted();
        $otherId = $this->upload($other, $selection, $this->jpeg())->assertAccepted()->json('id');
        $query = self::API.'?product_id='.$selection['product_id'];
        $this->actingAs($owner)->getJson($query)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.reference_sha256', $selection['reference_sha256'])->assertJsonMissingPath('data.0.user_id');
        $this->actingAs($other)->getJson($query)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $otherId);
        $availability = $this->actingAs($owner)->getJson(self::API.'/availability')->assertOk()->assertJsonStructure(['csrf_token', 'consent_version']);
        self::assertStringContainsString('no-store', $availability->headers->get('Cache-Control'));
        config(['interior_visualization.enabled' => false]);
        $this->actingAs($owner)->getJson($query)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.generation', 'disabled');
        $this->actingAs($owner)->deleteJson(self::API.'/'.$id)->assertNoContent();
        $this->actingAs($owner)->getJson($query)->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($other)->getJson($query)->assertOk()->assertJsonPath('data.0.id', $otherId);
        Http::assertNothingSent();
    }

    private function upload(User $owner, array $selection, string $bytes, string $key = 'abcdefghijklmnop')
    {
        return $this->actingAs($owner)->post(self::API, $selection + ['photo' => UploadedFile::fake()->createWithContent('private-room-original.jpg', $bytes)], ['Accept' => 'application/json', 'Idempotency-Key' => $key]);
    }

    private function reference(): array
    {
        $sku = Product::factory()->create();
        $bytes = $this->jpeg();
        $media = $sku->media()->create(['collection_name' => 'images', 'name' => 'Fixture', 'file_name' => 'fixture.jpg', 'mime_type' => 'image/jpeg', 'disk' => 'public', 'conversions_disk' => 'public', 'size' => strlen($bytes), 'manipulations' => [], 'custom_properties' => [], 'generated_conversions' => [], 'responsive_images' => []]);
        Storage::disk('public')->put($media->getPathRelativeToRoot(), $bytes);

        return ['product_id' => $sku->id, 'media_id' => $media->id, 'reference_sha256' => hash('sha256', $bytes), 'consent' => true, 'consent_version' => 'room-preparation-pilot-v1'];
    }

    private function jpeg(int $width = 320, int $height = 300): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 45, 95, 160));
        ob_start();
        imagejpeg($image);

        return ob_get_clean();
    }

    private function jpegWithExif(): string
    {
        // Minimal valid EXIF orientation=6; fictional comment proves original bytes aren't retained.
        $tiff = "II\x2a\x00\x08\x00\x00\x00\x01\x00\x12\x01\x03\x00\x01\x00\x00\x00\x06\x00\x00\x00\x00\x00\x00\x00";
        $exif = "Exif\0\0".$tiff;
        $comment = 'SYNTHETIC_GPS_COMMENT';

        return "\xff\xd8\xff\xe1".pack('n', strlen($exif) + 2).$exif."\xff\xfe".pack('n', strlen($comment) + 2).$comment.substr($this->jpeg(), 2);
    }
}
