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

    public function test_generation_is_scoped_consented_once_and_result_is_private_verified_and_deleted(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $selection = $this->reference();
        [$transport, $downloader] = $this->generationFixture();
        $consent = $this->actingAs($owner)->getJson(self::API.'/availability')->assertOk()->assertJsonPath('generation', 'available');
        $consent->assertJsonMissingPath('key')->assertJsonMissingPath('provider_scope');
        self::assertStringContainsString('Alibaba Cloud Qwen', $consent->json('consent_description'));
        $this->upload($owner, $selection, $this->jpeg())->assertUnprocessable();
        $selection['consent_version'] = $consent->json('consent_version');
        $id = $this->upload($owner, $selection, $this->jpeg(360, 300))->assertAccepted()->assertJsonPath('generated', false)->json('id');
        $this->upload($owner, $selection, $this->jpeg(360, 300))->assertAccepted()->assertJsonPath('id', $id);
        app(RoomPreparations::class)->prepare($id);
        $row = Preparation::findOrFail($id);
        self::assertSame('queued', $row->generation_status);
        $this->runGeneration($id);
        self::assertSame('accepted', $row->fresh()->generation_status);
        self::assertCount(1, $transport->requests);
        $body = $transport->requests[0][3];
        $images = $body['input']['messages'][0]['content'];
        $expectedRoom = Storage::disk('local')->get($row->privatePath());
        self::assertSame('data:image/jpeg;base64,'.base64_encode($expectedRoom), $images[0]['image']);
        $source = Product::findOrFail($selection['product_id'])->getFirstMedia('images');
        $reference = app(\App\Services\Interior\RoomPhoto::class)->normalizeBytes(Storage::disk('public')->get($source->getPathRelativeToRoot()));
        self::assertSame('data:image/jpeg;base64,'.base64_encode($reference['bytes']), $images[1]['image']);
        self::assertSame(1, $body['parameters']['n']);
        $this->actingAs($owner)->getJson(self::API.'/'.$id.'/result')->assertNotFound();
        $this->travel(2)->minutes();
        $this->runGeneration($id);
        self::assertSame('accepted', $row->fresh()->generation_status);
        $this->travel(2)->minutes();
        $this->runGeneration($id);
        self::assertSame('completed', $row->fresh()->generation_status);
        self::assertSame(['POST', 'GET', 'GET'], array_column($transport->requests, 0));
        self::assertCount(1, $downloader->urls);
        $this->actingAs($owner)->getJson(self::API.'/'.$id)->assertOk()->assertJsonPath('generated', true)->assertJsonPath('generation_status', 'completed')
            ->assertJsonMissingPath('task_id')->assertJsonMissingPath('result_sha256')->assertJsonMissingPath('generation_scope');
        $generated = $this->actingAs($owner)->get(self::API.'/'.$id.'/result')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        self::assertStringContainsString('no-store', $generated->headers->get('Cache-Control'));
        self::assertNotSame($expectedRoom, $generated->getContent());
        self::assertSame($row->fresh()->result_sha256, hash('sha256', $generated->getContent()));
        Storage::disk('public')->assertMissing($row->resultPath());
        $this->actingAs($other)->getJson(self::API.'/'.$id.'/result')->assertNotFound();
        $this->actingAs($owner)->deleteJson(self::API.'/'.$id)->assertNoContent();
        Storage::disk('local')->assertMissing($row->resultPath());
        Storage::disk('local')->assertMissing($row->privatePath());
        $this->actingAs($owner)->getJson(self::API.'/'.$id.'/result')->assertNotFound();
        self::assertSame(1, \Illuminate\Support\Facades\DB::table('interior_generation_attempts')->count());
        Http::assertNothingSent();
    }

    public function test_ambiguous_submission_not_retried_and_budget_not_refunded_by_cancel(): void
    {
        [$transport] = $this->generationFixture('timeout', 1);
        $owner = User::factory()->create();
        $selection = $this->reference();
        $selection['consent_version'] = $this->actingAs($owner)->getJson(self::API.'/availability')->json('consent_version');
        $id = $this->upload($owner, $selection, $this->jpeg())->assertAccepted()->json('id');
        app(RoomPreparations::class)->prepare($id);
        $this->runGeneration($id);
        self::assertSame('unknown', Preparation::findOrFail($id)->generation_status);
        $this->travel(3)->minutes();
        app(\App\Services\Interior\Generation\RoomGeneration::class)->dispatchPending();
        self::assertCount(1, $transport->requests);
        $this->actingAs($owner)->deleteJson(self::API.'/'.$id)->assertNoContent();
        $id2 = $this->upload($owner, $selection, $this->jpeg(), 'abcdefghijklmnop-2')->assertAccepted()->json('id');
        app(RoomPreparations::class)->prepare($id2);
        $this->runGeneration($id2);
        self::assertCount(1, $transport->requests);
        self::assertSame('failed', Preparation::findOrFail($id2)->generation_status);
        self::assertSame(1, \Illuminate\Support\Facades\DB::table('interior_generation_attempts')->count());
    }

    public function test_prior_local_consent_and_changed_provider_or_reference_never_send(): void
    {
        config(['interior_visualization.enabled' => true]);
        $owner = User::factory()->create();
        $selection = $this->reference();
        $local = $this->upload($owner, $selection, $this->jpeg())->assertAccepted()->json('id');
        [$transport] = $this->generationFixture();
        app(RoomPreparations::class)->prepare($local);
        self::assertNull(Preparation::findOrFail($local)->generation_status);
        $selection['consent_version'] = $this->actingAs($owner)->getJson(self::API.'/availability')->json('consent_version');
        $id = $this->upload($owner, $selection, $this->jpeg(), 'abcdefghijklmnop-2')->assertAccepted()->json('id');
        app(RoomPreparations::class)->prepare($id);
        $media = Product::findOrFail($selection['product_id'])->getFirstMedia('images');
        Storage::disk('public')->put($media->getPathRelativeToRoot(), $this->jpeg(330, 300));
        $this->runGeneration($id);
        self::assertSame('failed', Preparation::findOrFail($id)->generation_status);
        $selection = $this->reference();
        $selection['consent_version'] = $this->actingAs($owner)->getJson(self::API.'/availability')->json('consent_version');
        $id = $this->upload($owner, $selection, $this->jpeg(), 'abcdefghijklmnop-3')->assertAccepted()->json('id');
        app(RoomPreparations::class)->prepare($id);
        config(['interior_visualization.generation.key' => 'different-synthetic-key']);
        app(\App\Services\Interior\Generation\RoomGeneration::class)->dispatchPending();
        self::assertCount(0, $transport->requests);
    }

    public function test_cancellation_during_result_import_does_not_restore_file_or_access(): void
    {
        [$transport,$downloader] = $this->generationFixture('immediate');
        $owner = User::factory()->create();
        $selection = $this->reference();
        $selection['consent_version'] = $this->actingAs($owner)->getJson(self::API.'/availability')->json('consent_version');
        $id = $this->upload($owner, $selection, $this->jpeg())->assertAccepted()->json('id');
        app(RoomPreparations::class)->prepare($id);
        $this->runGeneration($id);
        $downloader->before = fn () => app(RoomPreparations::class)->cancel($owner->id, $id);
        $this->travel(2)->minutes();
        $this->runGeneration($id);
        $row = Preparation::findOrFail($id);
        self::assertSame('cancelled', $row->status);
        self::assertNull($row->result_sha256);
        Storage::disk('local')->assertMissing($row->resultPath());
        Storage::disk('local')->assertMissing($row->privatePath());
        self::assertCount(2, $transport->requests);
        $this->actingAs($owner)->getJson(self::API.'/'.$id.'/result')->assertNotFound();
    }

    public function test_generation_recovers_only_a_durably_accepted_task_and_bounds_polling(): void
    {
        [$transport] = $this->generationFixture('running');
        $owner = User::factory()->create();
        $selection = $this->reference();
        $selection['consent_version'] = $this->actingAs($owner)->getJson(self::API.'/availability')->json('consent_version');
        $id = $this->upload($owner, $selection, $this->jpeg())->assertAccepted()->json('id');
        app(RoomPreparations::class)->prepare($id);
        $this->runGeneration($id);
        $row = Preparation::findOrFail($id);
        self::assertSame('accepted', $row->generation_status);
        // Model the worker process dying after durable task acceptance but before its local state commit.
        $row->update(['generation_status' => 'submitting', 'generation_next_at' => now()]);
        $this->runGeneration($id);
        self::assertSame('accepted', $row->fresh()->generation_status);
        self::assertCount(1, $transport->requests);
        for ($i = 0; $i < 15; $i++) {
            $this->travel(2)->minutes();
            $this->runGeneration($id);
        }
        self::assertSame('unknown', $row->fresh()->generation_status);
        self::assertSame(15, (int) $row->fresh()->generation_polls);
        self::assertCount(16, $transport->requests);
        foreach (array_slice($transport->requests, 1) as [$method, $url]) {
            self::assertSame('GET', $method);
            self::assertStringEndsWith('/api/v1/tasks/00000000-0000-4000-8000-000000000001', $url);
        }
        $this->actingAs($owner)->getJson(self::API.'/'.$id.'/result')->assertNotFound();
        $id2 = $this->upload($owner, $selection, $this->jpeg(), 'abcdefghijklmnop-2')->assertAccepted()->json('id');
        app(RoomPreparations::class)->prepare($id2);
        // Crash before task acceptance: recovery must not submit, even when no claim has yet been recorded.
        Preparation::findOrFail($id2)->update(['generation_status' => 'submitting', 'generation_next_at' => now()]);
        $this->runGeneration($id2);
        self::assertSame('unknown', Preparation::findOrFail($id2)->generation_status);
        self::assertCount(16, $transport->requests);
    }

    public function test_expired_result_and_corruption_are_not_served_and_cleanup_still_runs_when_disabled(): void
    {
        [$transport] = $this->generationFixture('immediate');
        $owner = User::factory()->create();
        $selection = $this->reference();
        $selection['consent_version'] = $this->actingAs($owner)->getJson(self::API.'/availability')->json('consent_version');
        $id = $this->upload($owner, $selection, $this->jpeg())->assertAccepted()->json('id');
        app(RoomPreparations::class)->prepare($id);
        $this->runGeneration($id);
        $this->travel(2)->minutes();
        $this->runGeneration($id);
        $row = Preparation::findOrFail($id);
        self::assertSame('completed', $row->generation_status);
        Storage::disk('local')->put($row->resultPath(), 'corrupted');
        $this->actingAs($owner)->getJson(self::API.'/'.$id.'/result')->assertNotFound();
        $this->travel(25)->hours();
        config(['interior_visualization.enabled' => false, 'interior_visualization.generation.enabled' => false]);
        self::assertSame(1, app(RoomPreparations::class)->prune());
        Storage::disk('local')->assertMissing($row->resultPath());
        Storage::disk('local')->assertMissing($row->privatePath());
        self::assertSame(1, \Illuminate\Support\Facades\DB::table('interior_generation_attempts')->count());
        self::assertCount(2, $transport->requests);
    }

    public function test_partial_result_write_is_never_published_as_generated(): void
    {
        [$transport] = $this->generationFixture('immediate');
        $owner = User::factory()->create();
        $selection = $this->reference();
        $selection['consent_version'] = $this->actingAs($owner)->getJson(self::API.'/availability')->json('consent_version');
        $id = $this->upload($owner, $selection, $this->jpeg())->assertAccepted()->json('id');
        app(RoomPreparations::class)->prepare($id);
        $this->runGeneration($id);
        $row = Preparation::findOrFail($id);
        $disk = Storage::disk('local');
        $failing = \Mockery::mock($disk)->makePartial();
        $failing->shouldReceive('put')->once()->andReturnUsing(function ($path, $bytes, $options) use ($disk) {
            // Simulate a short local write that incorrectly reports success.
            $disk->put($path, substr($bytes, 0, 100), $options);

            return true;
        });
        Storage::set('local', $failing);
        $this->travel(2)->minutes();
        $this->runGeneration($id);
        Storage::set('local', $disk);
        self::assertSame('unknown', $row->fresh()->generation_status);
        self::assertNull($row->fresh()->result_sha256);
        $this->actingAs($owner)->getJson(self::API.'/'.$id)->assertOk()->assertJsonPath('generated', false);
        $this->actingAs($owner)->getJson(self::API.'/'.$id.'/result')->assertNotFound();
        $disk->assertMissing($row->resultPath());
        $disk->assertExists($row->privatePath());
        self::assertCount(2, $transport->requests);
    }

    public function test_transport_rejects_unapproved_locator_without_any_outbound_request(): void
    {
        $this->generationFixture();
        $transport = app(\App\Services\Interior\Generation\QwenHttpTransport::class);
        foreach (['http://fixture.oss-ap-southeast-1.aliyuncs.com/x', 'https://other.example.test/x', 'https://fixture.oss-ap-southeast-1.aliyuncs.com:444/x', 'https://fixture.oss-ap-southeast-1.aliyuncs.com@other.example.test/x'] as $locator) {
            self::assertNull($transport->download($locator));
        }
    }

    private function generationFixture(string $mode = 'normal', int $limit = 3): array
    {
        config(['interior_visualization.enabled' => true, 'interior_visualization.generation' => [
            'enabled' => true, 'provider' => 'qwen', 'workspace' => 'fixture', 'region' => 'ap-southeast-1',
            'model' => 'qwen-image-2.1-pro', 'credential_profile' => 'fixture', 'key' => 'synthetic-only-key-123',
            'result_hosts' => 'fixture.oss-ap-southeast-1.aliyuncs.com', 'daily_limit' => $limit,
        ]]);
        $transport = new class($mode) implements \App\Services\Interior\Generation\ImageProviderTransport
        {
            public array $requests = [];

            public function __construct(private string $mode) {}

            public function request(string $method, string $endpoint, array $headers, ?array $body = null): array
            {
                $this->requests[] = [$method, $endpoint, $headers, $body];
                if ($this->mode === 'timeout') {
                    throw new \RuntimeException('Synthetic timeout');
                }
                $task = '00000000-0000-4000-8000-000000000001';
                $state = $method === 'POST' ? 'PENDING' : (($this->mode === 'running' || ($this->mode === 'normal' && count($this->requests) === 2)) ? 'RUNNING' : 'SUCCEEDED');

                return ['status' => 200, 'body' => ['output' => ['task_status' => $state, 'task_id' => $task,
                    'choices' => [['message' => ['content' => [['image' => 'https://fixture.oss-ap-southeast-1.aliyuncs.com/synthetic.jpg']]]]]]]];
            }
        };
        $downloader = new class($this->jpeg(380, 300)) implements \App\Services\Interior\Generation\ResultImageDownloader
        {
            public array $urls = [];

            public $before = null;

            public function __construct(private string $bytes) {}

            public function download(string $locator): ?string
            {
                $this->urls[] = $locator;
                if ($this->before) {
                    ($this->before)();
                }

                return $this->bytes;
            }
        };
        $this->app->instance(\App\Services\Interior\Generation\ImageProviderTransport::class, $transport);
        $this->app->instance(\App\Services\Interior\Generation\ResultImageDownloader::class, $downloader);

        return [$transport, $downloader];
    }

    private function runGeneration(string $id): void
    {
        $service = app(\App\Services\Interior\Generation\RoomGeneration::class);
        $service->dispatchPending();
        $token = Preparation::findOrFail($id)->generation_dispatch_token;
        self::assertNotNull($token);
        $job = new \App\Jobs\GenerateInteriorRoom($id, $token);
        $job->handle($service);
        $job->handle($service);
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
