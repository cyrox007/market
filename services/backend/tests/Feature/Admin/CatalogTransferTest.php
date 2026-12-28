<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\CatalogTransferPage;
use App\Models\Product\Product;
use App\Models\User;
use App\Services\Catalog\Transfer\CatalogTransfer;
use App\Services\Catalog\Transfer\OpenCartCardParser;
use App\Services\Catalog\Transfer\TransferRetry;
use App\Services\Catalog\Transfer\TransferSources;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CatalogTransferTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::preventStrayRequests();
        config(['catalog_import.config.svetofor_1c.api_key' => '', 'catalog_import.config.svetofor_1c.base_url' => '']);
    }

    private function runWithFile(string $format = 'Xlsx', array $data = [['00123', '56', '24990']]): int
    {
        $run = DB::table('catalog_transfer_runs')->insertGetId(['status' => 'running', 'created_at' => now(), 'updated_at' => now()]);
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->fromArray([['sku', 'product_id', 'price'], ...$data]);
        $sheet->getStyle('A2')->getNumberFormat()->setFormatCode('00000');
        $path = 'test-'.$run.'.'.strtolower($format);
        ($format === 'Xlsx' ? new Xlsx($book) : new Xls($book))->save(Storage::disk('local')->path($path));
        $book->disconnectWorksheets();
        DB::table('catalog_transfer_files')->insert([
            'run_id' => $run, 'name' => $path, 'path' => $path,
            'mapping' => json_encode(['sheet' => '', 'header' => 1, 'code' => 'A', 'old_id' => 'B', 'price' => 'C']),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $run;
    }

    public function test_xls_and_xlsx_preserve_zero_codes_and_checkpoints(): void
    {
        foreach (['Xlsx', 'Xls'] as $format) {
            $run = $this->runWithFile($format, [[123, '56', '24990']]);
            $service = app(CatalogTransfer::class);
            $service->step($run);
            $this->assertDatabaseHas('catalog_transfer_rows', ['run_id' => $run, 'code' => '00123', 'old_id' => 56]);
            // Simulate a resumed file at a previous checkpoint: upsert key prevents duplicate rows.
            DB::table('catalog_transfer_files')->where('run_id', $run)->update(['status' => 'pending', 'cursor' => 1]);
            $service->step($run);
            $this->assertSame(1, DB::table('catalog_transfer_rows')->where('run_id', $run)->count());
        }
    }

    public function test_ozon_transfer_uses_one_c_price_and_skips_active_products(): void
    {
        config([
            'catalog_transfer.ozon_client_id' => '123',
            'catalog_transfer.ozon_api_key' => 'test-key',
            'catalog_import.config.svetofor_1c.base_url' => 'https://api.svetofor-mebel.ru',
        ]);
        $active = Product::factory()->create(['external_id' => '00124', 'state' => 'active']);
        Http::fake([
            'api-seller.ozon.ru/v3/product/list' => Http::response(['result' => ['last_id' => '', 'items' => [
                ['offer_id' => '00123', 'product_id' => 101],
                ['offer_id' => '00124', 'product_id' => 102],
                ['offer_id' => '00125', 'product_id' => 103],
            ]]]),
            'api-seller.ozon.ru/v3/product/info/list' => fn ($request) => Http::response(['items' => [
                (int) $request['product_id'][0] === 103
                    ? ['id' => 103, 'offer_id' => '00125', 'name' => 'Позиция без цены', 'description_category_id' => 22, 'type_id' => 31]
                    : ['id' => 101, 'offer_id' => '00123', 'name' => 'Название Ozon', 'price' => '200', 'description_category_id' => 21, 'type_id' => 31],
            ]]),
            'api-seller.ozon.ru/v1/product/info/description' => Http::response(['result' => ['description' => 'Описание Ozon']]),
            'api-seller.ozon.ru/v4/product/info/attributes' => fn ($request) => Http::response(['result' => [
                ['id' => (int) $request['filter']['product_id'][0], 'attributes' => [['id' => 450, 'values' => [['value' => 'ЛДСП']]]]],
            ]]),
            'api-seller.ozon.ru/v1/description-category/attribute' => fn ($request) => (int) $request['description_category_id'] === 22 ? Http::response([], 403) : Http::response(['result' => [
                ['id' => 450, 'name' => 'Материал корпуса'],
            ]]),
            'api.svetofor-mebel.ru/*/products/00123/stocks' => Http::response([]),
            'api.svetofor-mebel.ru/*/products/00123' => Http::response(['externalId' => '00123', 'price' => 100]),
            'api.svetofor-mebel.ru/*/products/00125' => Http::response([], 404),
        ]);
        $run = DB::table('catalog_transfer_runs')->insertGetId([
            'status' => 'running', 'apply_enabled' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('catalog_transfer_files')->insert([
            'run_id' => $run, 'name' => 'Ozon и 1С', 'path' => \App\Services\Catalog\Transfer\OzonTransfer::SOURCE,
            'mapping' => '{}', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $transfer = app(CatalogTransfer::class);
        for ($step = 0; $step < 20 && $transfer->step($run) >= 0; $step++) {
            $this->travel(2)->seconds();
        }

        $product = Product::where('external_id', '00123')->firstOrFail();
        $this->assertSame('active', (string) $product->state);
        $this->assertSame('Название Ozon', $product->name);
        $this->assertSame('Описание Ozon', $product->description);
        $this->assertSame(100.0, (float) $product->price);
        $this->assertTrue($product->attributes()->where('name', 'Материал корпуса')->exists());
        $this->assertSame($active->name, $active->fresh()->name);
        $this->assertDatabaseHas('catalog_transfer_rows', ['run_id' => $run, 'code' => '00124', 'status' => 'skipped']);
        $incomplete = Product::where('external_id', '00125')->firstOrFail();
        $this->assertSame('active', (string) $incomplete->state);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        \App\Services\Catalog\Transfer\OzonTransfer::requirePriceForPurchase($incomplete);
    }

    public function test_ozon_enrichment_preserves_explicitly_managed_or_locked_existing_draft_price(): void
    {
        config(['catalog_transfer.ozon_client_id'=>'synthetic','catalog_transfer.ozon_api_key'=>'synthetic',
            'catalog_import.config.svetofor_1c.base_url'=>'https://api.svetofor-mebel.ru',
            'catalog_import.config.svetofor_1c.price_auto_enabled'=>true]);
        $product=Product::factory()->create(['external_id'=>'00001','sku'=>'00001','state'=>'draft','price'=>2800,'original_price'=>3000]);
        $run=DB::table('catalog_transfer_runs')->insertGetId(['status'=>'running','apply_enabled'=>true]);
        $file=DB::table('catalog_transfer_files')->insertGetId(['run_id'=>$run,'name'=>'synthetic','path'=>'synthetic','mapping'=>'{}','status'=>'done']);
        $id=DB::table('catalog_transfer_rows')->insertGetId(['run_id'=>$run,'file_id'=>$file,'row_number'=>1,'code'=>'00001','status'=>'pending',
            'source'=>json_encode(['ozon_product_id'=>'101'])]);
        Http::preventStrayRequests();
        Http::fake([
            'api-seller.ozon.ru/v3/product/info/list'=>Http::response(['items'=>[['id'=>101,'offer_id'=>'00001','name'=>'Fixture name']]]),
            'api-seller.ozon.ru/v1/product/info/description'=>Http::response(['result'=>['description'=>'Fixture description']]),
            'api.svetofor-mebel.ru/*/products/00001'=>Http::response(['externalId'=>'00001','price'=>1000]),
            'api.svetofor-mebel.ru/*/products/00001/stocks'=>Http::response([]),
        ]);
        $service=app(\App\Services\Catalog\Transfer\OzonTransfer::class);
        $result=null;
        for ($attempt=0;$attempt<4;$attempt++) {
            try {
                $result=$service->process(DB::table('catalog_transfer_rows')->find($id),true);
                break;
            } catch (TransferRetry) {
                $this->travel(2)->seconds(); // Respect the original per-host import throttle.
            }
        }
        $this->assertSame('applied',$result[0] ?? null);
        $this->assertEquals(2800,$product->fresh()->price);
        $this->assertEquals(3000,$product->fresh()->original_price);
        $this->assertEquals('Fixture name',$product->fresh()->name);
    }

    public function test_complete_ozon_group_keeps_sku_ids_and_incomplete_group_is_published_separately(): void
    {
        $run = DB::table('catalog_transfer_runs')->insertGetId(['status' => 'running', 'apply_enabled' => true]);
        $file = DB::table('catalog_transfer_files')->insertGetId([
            'run_id' => $run, 'name' => 'Ozon и 1С', 'path' => \App\Services\Catalog\Transfer\OzonTransfer::SOURCE,
            'mapping' => '{}', 'status' => 'done',
        ]);
        $products = [];
        foreach (['00123' => '101', '00124' => '101', '00125' => '102'] as $code => $model) {
            $products[$code] = Product::factory()->create(['external_id' => $code, 'state' => 'draft']);
            DB::table('catalog_transfer_rows')->insert([
                'run_id' => $run, 'file_id' => $file, 'row_number' => count($products), 'code' => $code,
                'status' => 'applied', 'applied_product_id' => $products[$code]->id,
                'source' => json_encode(['ozon_model_id' => $model, 'ozon_model_count' => 2]),
                'result' => json_encode(['ozon_category' => '21:31', 'issues' => []]),
            ]);
        }
        $groups = app(\App\Services\Catalog\Transfer\OzonVariantGroups::class);
        $this->assertTrue($groups->step($run));
        $this->assertTrue($groups->step($run));
        $this->assertFalse($groups->step($run));

        $first = $products['00123']->fresh();
        $second = $products['00124']->fresh();
        $third = $products['00125']->fresh();
        $this->assertNotNull($first->parent_product_id);
        $this->assertSame($first->parent_product_id, $second->parent_product_id);
        $this->assertSame('00123', $first->external_id);
        $this->assertSame('00124', $second->external_id);
        $this->assertSame('active', (string) $first->state);
        $this->assertSame('active', (string) $third->state);
        $this->assertNull($third->parent_product_id);

        $mapped = \App\Models\Product\Category::factory()->create();
        $manual = \App\Models\Product\Category::factory()->create();
        $third->taxons()->attach($manual->id);
        $mapping = app(\App\Services\Catalog\Transfer\OzonCategoryMapping::class);

        $this->assertSame(1, $mapping->saveAndApply('21:31', $mapped));
        $this->assertSame($mapped->id, $mapping->categoryId('21:31'));
        $this->assertTrue(Product::findOrFail($first->parent_product_id)->taxons()->whereKey($mapped->id)->exists());
        $this->assertSame([$manual->id], $third->taxons()->pluck('taxons.id')->all());
        $this->assertSame(0, $mapping->saveAndApply('21:31', $mapped));
    }

    public function test_conflicting_prices_are_not_applied_and_unmatched_rows_do_not_create_products(): void
    {
        $product = Product::factory()->create(['external_id' => '00123', 'price' => 500]);
        Http::fake(['svetofor-mebel.ru/*' => Http::response('<div id="content"><h1>Старый товар</h1></div>')]);
        $run = $this->runWithFile('Xlsx', [['00123', 56, 100], ['00123', 56, 200], ['UNKNOWN', 57, 10]]);
        $service = app(CatalogTransfer::class);
        for ($i = 0; $i < 5; $i++) {
            $service->step($run);
        }
        $this->assertSame(2, DB::table('catalog_transfer_rows')->where('status', 'conflict')->count());
        $this->assertDatabaseHas('catalog_transfer_rows', ['code' => 'UNKNOWN', 'status' => 'unmatched']);
        $this->assertEquals(500, $product->fresh()->price);
        $this->assertSame(1, Product::count());
        Http::assertSentCount(1);
    }

    public function test_parser_scopes_images_and_marks_categories_incomplete(): void
    {
        $parser = new OpenCartCardParser;
        $result = $parser->parse('<ul class="breadcrumb"><li><a href="https://svetofor-mebel.ru/index.php?route=product/category&amp;path=73_111">Прямые диваны</a></li></ul><div id="content"><h1>Диван</h1><ul class="thumbnails"><li><a href="/image/cache/catalog/test-1000x1000.jpg">Фото</a></li><li><a href="https://evil.test/image/test.jpg">Нет</a></li></ul><div class="related"><a href="/image/related.jpg">Другой товар</a></div></div>');
        $this->assertSame('Диван', $result['name']);
        $this->assertSame(['https://svetofor-mebel.ru/image/cache/catalog/test-1000x1000.jpg'], $result['images']);
        $this->assertSame('73_111', $result['category_trail'][0]['path']);
        $this->assertFalse($result['category_membership_complete']);
        $this->assertNull($parser->imageUrl('https://svetofor-mebel.ru/image/%2e%2e/private'));
        $this->assertNull($parser->imageUrl('http://svetofor-mebel.ru/image/a.jpg'));
    }

    public function test_source_respects_retry_after(): void
    {
        Http::fake(['svetofor-mebel.ru/*' => Http::response('', 429, ['Retry-After' => '60'])]);
        try {
            app(TransferSources::class)->card(56);
            $this->fail('Retry expected');
        } catch (TransferRetry $retry) {
            $this->assertSame(61, $retry->delay);
        }
    }

    public function test_source_does_not_follow_redirects(): void
    {
        Http::fake(['svetofor-mebel.ru/*' => Http::response('', 302, ['Location' => 'http://127.0.0.1'])]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP 302');
        app(TransferSources::class)->card(56);
    }

    public function test_matching_variant_is_read_only_and_pause_stops_work(): void
    {
        $parent = Product::factory()->create();
        $variant = Product::factory()->create(['external_id' => '00123', 'parent_product_id' => $parent->id, 'price' => 700]);
        $run = $this->runWithFile();
        Http::fake(['svetofor-mebel.ru/*' => Http::response('<div id="content"><h1>Матрас</h1><ul class="thumbnails"><li><a href="/image/a.jpg">Фото</a></li></ul></div>')]);
        $service = app(CatalogTransfer::class);
        DB::table('catalog_transfer_runs')->where('id', $run)->update(['status' => 'paused']);
        $this->assertSame(-1, $service->step($run));
        $this->assertSame(0, DB::table('catalog_transfer_rows')->count());
        DB::table('catalog_transfer_runs')->where('id', $run)->update(['status' => 'running']);
        $service->step($run);
        $service->step($run);
        $row = DB::table('catalog_transfer_rows')->first();
        $this->assertSame('matched', $row->status);
        $this->assertSame($variant->id, json_decode($row->result, true)['product']['id']);
        $this->assertEquals(700, $variant->fresh()->price);
        $service->step($run);
        $this->assertDatabaseHas('catalog_transfer_runs', ['id' => $run, 'status' => 'review']);
    }

    public function test_admin_page_renders_and_has_pause_resume_but_no_apply_action(): void
    {
        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('super_admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        $id = $this->runWithFile();
        Livewire::test(CatalogTransferPage::class)->assertSuccessful()->assertSee('Перенос каталога из Ozon и 1С')
            ->call('pause')->assertHasNoErrors();
        $this->assertDatabaseHas('catalog_transfer_runs', ['id' => $id, 'status' => 'paused']);
        \Illuminate\Support\Facades\Queue::fake();
        Livewire::test(CatalogTransferPage::class)->call('start')->assertHasNoErrors();
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\AnalyzeCatalogTransfer::class);
        $this->assertFalse(method_exists(CatalogTransferPage::class, 'apply'));
    }

    public function test_admin_can_start_ozon_import_without_preview(): void
    {
        config(['catalog_transfer.ozon_client_id' => '123', 'catalog_transfer.ozon_api_key' => 'test-key']);
        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('super_admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        \Illuminate\Support\Facades\Queue::fake();

        Livewire::test(CatalogTransferPage::class)->assertSee('Запустить перенос товаров')
            ->call('createOzonRun', true)->assertHasNoErrors();

        $run = DB::table('catalog_transfer_runs')->latest('id')->first();
        $file = DB::table('catalog_transfer_files')->where('run_id', $run->id)->first();
        $this->assertSame('running', $run->status);
        $this->assertTrue((bool) $run->apply_enabled);
        $this->assertTrue(json_decode($file->mapping, true)['direct_apply']);
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\AnalyzeCatalogTransfer::class);
    }

    public function test_guest_cannot_access_page(): void
    {
        $this->assertFalse(CatalogTransferPage::canAccess());
        Livewire::test(CatalogTransferPage::class)->assertForbidden();
    }

    public function test_only_progress_polls_and_stops_after_completion_or_pause(): void
    {
        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('super_admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        $id = $this->runWithFile();
        $this->runWithFile(); // The child must retain the selected run, not silently select the latest.
        $progress = Livewire::test(\App\Livewire\CatalogTransferProgress::class, ['runId' => $id]);
        $progress->assertSet('runId', $id)->assertSeeHtml('wire:poll.5s')
            ->assertDontSee('Товары и замечания')->assertDontSee('Загрузить и перенести товары');
        foreach (['paused', 'review', 'review_errors'] as $status) {
            DB::table('catalog_transfer_runs')->where('id', $id)->update(['status' => $status]);
            $progress->call('$refresh')->assertDontSeeHtml('wire:poll');
        }
        $template = file_get_contents(resource_path('views/filament/pages/catalog-transfer.blade.php'));
        $this->assertStringNotContainsString('wire:poll', $template);
        $this->assertStringContainsString('wire:target="createOzonRun"', $template);
    }

    public function test_admin_uploads_file_and_repeated_start_does_not_duplicate_jobs(): void
    {
        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('super_admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        $this->runWithFile();
        $file = DB::table('catalog_transfer_files')->first();
        $upload = \Illuminate\Http\UploadedFile::fake()->createWithContent('catalog.xlsx', Storage::disk('local')->get($file->path));
        \Illuminate\Support\Facades\Queue::fake();
        $page = Livewire::test(CatalogTransferPage::class)->set('uploads', [$upload])->call('createRun')->assertHasNoErrors();
        $newRun = DB::table('catalog_transfer_runs')->latest('id')->first();
        $this->assertSame('running', $newRun->status);
        $this->assertEquals(1, $newRun->apply_enabled);
        $this->assertDatabaseHas('catalog_transfer_files', ['run_id' => $newRun->id, 'name' => 'catalog.xlsx']);
        $page->call('start')->call('start')->assertHasNoErrors();
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\AnalyzeCatalogTransfer::class, 1);
    }

    public function test_api_token_is_encrypted_and_not_echoed(): void
    {
        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('super_admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        $token = str_repeat('secret-key-', 4);
        Livewire::test(CatalogTransferPage::class)->set('apiToken', $token)->call('saveApiToken')
            ->assertHasNoErrors()->assertSet('apiToken', '')->assertDontSee($token);
        $stored = DB::table('catalog_transfer_settings')->where('key', 'api_token')->value('value');
        $this->assertNotSame($token, $stored);
        $this->assertSame($token, app(\App\Services\Catalog\Transfer\TransferApiSettings::class)->config()['api_key']);
    }

    public function test_rows_without_price_do_not_bypass_conflicts_in_other_files(): void
    {
        Product::factory()->create(['external_id' => '00123']);
        $run = $this->runWithFile('Xlsx', [['00123', 56, 100], ['00123', 56, 200], ['00123', '', '']]);
        $service = app(CatalogTransfer::class);
        for ($i = 0; $i < 4; $i++) {
            $service->step($run);
        }
        $this->assertSame(3, DB::table('catalog_transfer_rows')->where('status', 'conflict')->count());
        Http::assertNothingSent();
    }

    public function test_formula_error_does_not_stop_other_rows(): void
    {
        $run = $this->runWithFile('Xlsx', [['=1+2', 56, 100], ['MISSING', 57, 200]]);
        Http::fake(['svetofor-mebel.ru/*' => Http::response('<div id="content"><h1>Товар</h1></div>')]);
        $service = app(CatalogTransfer::class);
        $service->step($run);
        $service->step($run);
        $this->assertDatabaseHas('catalog_transfer_rows', ['row_number' => 2, 'status' => 'error']);
        $this->assertDatabaseHas('catalog_transfer_rows', ['row_number' => 3, 'status' => 'unmatched']);
    }

    public function test_old_storefront_theme_gallery_is_supported(): void
    {
        $result = app(OpenCartCardParser::class)->parse('<div class="content-container"><div class="container"><h1>Вега-10</h1><div class="thumbnails"><div class="image-main"><a href="https://svetofor-mebel.ru/image/cache/catalog/vega-1000x1000.png">Фото</a></div></div></div></div>');
        $this->assertSame('Вега-10', $result['name']);
        $this->assertCount(1, $result['images']);
    }

    public function test_auxiliary_images_join_by_old_id_not_sheet_row(): void
    {
        $run = $this->runWithFile('Xlsx', [['00123', 56, 100]]);
        $file = DB::table('catalog_transfer_files')->where('run_id', $run)->first();
        $path = Storage::disk('local')->path($file->path);
        $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
        $book->createSheet()->setTitle('AdditionalImages')->fromArray([
            ['product_id', 'image', 'sort_order'],
            [9999, 'catalog/unrelated.jpg', 0],
            [56, 'catalog/correct.jpg', 0],
        ]);
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();
        app(CatalogTransfer::class)->step($run);
        $source = json_decode(DB::table('catalog_transfer_rows')->where('run_id', $run)->value('source'), true);
        $this->assertSame(['https://svetofor-mebel.ru/image/catalog/correct.jpg'], $source['images']);
    }

    public function test_api_verifies_code_and_keeps_credentials_out_of_results(): void
    {
        config(['catalog_import.config.svetofor_1c.api_key' => 'test-secret', 'catalog_import.config.svetofor_1c.base_url' => 'https://api.example.test']);
        Http::fake(['api.example.test/*' => Http::response(['externalId' => '00123', 'payload' => ['name' => 'Товар'], 'price' => 500])]);
        $result = app(TransferSources::class)->api('00123');
        $this->assertSame('found', $result['status']);
        $this->assertStringNotContainsString('test-secret', json_encode($result));
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer test-secret') && str_ends_with($request->url(), '/00123'));
    }

    public function test_api_catalog_can_be_read_without_token(): void
    {
        config(['catalog_import.config.svetofor_1c.api_key' => '', 'catalog_import.config.svetofor_1c.base_url' => 'https://api.example.test']);
        Http::fake(['api.example.test/*' => Http::response(['externalId' => '00123', 'payload' => []])]);
        $this->assertSame('found', app(TransferSources::class)->api('00123')['status']);
        Http::assertSent(fn ($request) => ! $request->hasHeader('Authorization'));
    }

    public function test_category_candidates_require_parent_chain(): void
    {
        $root = \App\Models\Product\Category::factory()->create(['name' => 'Мягкая мебель']);
        $child = \App\Models\Product\Category::factory()->create(['name' => 'Прямые диваны', 'parent_id' => $root->id]);
        \App\Models\Product\Category::factory()->create(['name' => 'Прямые диваны']);
        $matches = app(\App\Services\Catalog\Transfer\TransferCategoryMatcher::class)->candidates([
            ['name' => 'МЯГКАЯ МЕБЕЛЬ'], ['name' => 'Прямые диваны'],
        ]);
        $this->assertSame([$child->id], array_column($matches, 'id'));
    }

    public function test_temporary_errors_are_bounded_and_logged(): void
    {
        Product::factory()->create(['external_id' => '00123']);
        $run = $this->runWithFile();
        $this->mock(TransferSources::class, function ($mock): void {
            $mock->shouldReceive('card')->times(5)->andThrow(new TransferRetry(61));
        });
        $service = app(CatalogTransfer::class);
        $service->step($run);
        for ($i = 0; $i < 5; $i++) {
            $delay = $service->step($run);
            $this->assertSame($i < 4 ? 61 : 1, $delay);
        }
        $this->assertDatabaseHas('catalog_transfer_rows', ['status' => 'error', 'attempts' => 5]);
        $this->assertSame(5, DB::table('catalog_transfer_events')->where('level', 'warning')->count());
    }

    public function test_analysis_records_full_api_preview_without_changing_product(): void
    {
        $product = Product::factory()->create(['sku' => '00123', 'price' => 500, 'stock' => 7]);
        $run = $this->runWithFile(data: [['00123', '', '900']]);
        $data = ['status' => 'found', 'external_id' => '00123', 'payload' => ['name' => 'API товар'],
            'stocks' => [['stockId' => 'W1', 'stockName' => 'Липецк', 'count' => 12]],
            'characteristics' => [['name' => 'Производитель', 'values' => ['Эра']]]];
        $this->mock(TransferSources::class)->shouldReceive('enrichment')->once()->with('00123')->andReturn($data);
        $service = app(CatalogTransfer::class);
        $service->step($run);
        $service->step($run);
        $row = DB::table('catalog_transfer_rows')->where('run_id', $run)->first();
        $this->assertSame($data, json_decode($row->result, true)['api']);
        $this->assertNull($row->api_applied_at);
        $this->assertEquals(500, $product->fresh()->price);
        $this->assertEquals(7, $product->fresh()->stock);
    }

    public function test_api_progress_distinguishes_missing_failed_and_pending_rows(): void
    {
        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('super_admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        $run = $this->runWithFile(data: [['MISSING', '', '100'], ['FAILED', '', '100'], ['PENDING', '', '100']]);
        app(CatalogTransfer::class)->step($run);
        DB::table('catalog_transfer_runs')->where('id', $run)->update(['apply_enabled' => true]);
        DB::table('catalog_transfer_rows')->where('run_id', $run)->update(['table_applied_at' => now()]);
        DB::table('catalog_transfer_rows')->where('run_id', $run)->where('code', 'MISSING')->update(['status' => 'applied_waiting', 'result' => json_encode(['api' => ['status' => 'not_found']])]);
        DB::table('catalog_transfer_rows')->where('run_id', $run)->where('code', 'FAILED')->update(['status' => 'applied_waiting']);
        Livewire::test(\App\Livewire\CatalogTransferProgress::class, ['runId' => $run])
            ->assertViewHas('apiMissingTotal', 1)->assertViewHas('apiFailedTotal', 1)->assertViewHas('apiPendingTotal', 1)
            ->assertDontSee('Ожидают API:')->assertDontSee('Продолжить');
    }
}
