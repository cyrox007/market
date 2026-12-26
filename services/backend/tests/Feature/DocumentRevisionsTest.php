<?php

namespace Tests\Feature;

use App\Filament\Resources\Documents\Pages\EditDocumentCategory;
use App\Filament\Resources\Documents\RelationManagers\DocumentsRelationManager;
use App\Models\Order\Order;
use App\Models\Page\DocumentCategory;
use App\Models\Page\LegalDocumentAcceptance;
use App\Models\Page\SiteDocument;
use App\Models\Product\Product;
use App\Models\Settings\ContactSettings;
use App\Models\User;
use App\Services\Documents\DocumentRevisions;
use App\Services\Documents\LegalAcceptance;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DocumentRevisionsTest extends TestCase
{
    private User $admin;
    private DocumentCategory $category;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Storage::fake('local');
        $this->admin = User::factory()->create();
        $this->admin->assignRole(Role::findOrCreate('admin', 'web'));
        $this->category = DocumentCategory::query()->create(['title' => 'Синтетические документы', 'is_published' => true]);
    }

    private function legal(string $body = 'Синтетический текст № 1'): SiteDocument
    {
        return $this->category->documents()->create(['title' => 'Синтетическая оферта', 'document_kind' => 'offer', 'body' => $body]);
    }

    private function reject(callable $action): void
    {
        try {
            $action();
            $this->fail('Expected validation rejection');
        } catch (ValidationException $error) {
            $this->assertNotEmpty($error->errors());
        }
    }

    public function test_draft_is_private_and_an_explicit_publish_creates_a_frozen_revision(): void
    {
        $draft = $this->legal();
        $this->getJson("/api/v1/documents/{$draft->id}/revision")->assertNotFound();
        $this->getJson('/api/v1/documents')->assertJsonCount(0, 'categories');
        $settings = ContactSettings::getInstance();
        $settings->update(['company_name' => 'Синтетическая организация']);
        $document = app(DocumentRevisions::class)->publish($draft, $this->admin);
        $this->assertTrue($document->sealed);
        $this->assertSame(1, $document->revision);
        $this->assertSame('legal:offer', $document->current_key);
        $this->assertSame($this->admin->id, $document->published_by);
        $this->assertNotNull($document->published_at);
        $this->assertSame('Синтетическая организация', $document->organization_snapshot['company_name']);
        $this->getJson("/api/v1/documents/{$document->id}/revision")->assertOk()
            ->assertJsonPath('document.body', $draft->body)
            ->assertJsonPath('document.content_sha256', $document->content_sha256)
            ->assertJsonMissingPath('document.organization_snapshot')
            ->assertJsonMissingPath('document.published_by');
        $settings->update(['company_name' => 'Новое имя']);
        $this->assertSame('Синтетическая организация', $document->fresh()->organization_snapshot['company_name']);
        $this->assertTrue(DocumentRevisions::matchesContentHash($document->fresh()));
        $this->reject(fn () => $draft->update(['body' => 'Подмена из устаревшей формы']));
        $this->reject(fn () => $document->fresh()->delete());
        $this->reject(fn () => $document->fresh()->writeLifecycle(['body' => 'Подмена']));
    }

    public function test_stale_quiet_orm_save_and_delete_cannot_mutate_sealed_content(): void
    {
        $draft = $this->legal();
        $quietEditor = $draft->fresh();
        $deletingEditor = $draft->fresh();
        $published = app(DocumentRevisions::class)->publish($draft, $this->admin);
        $original = $published->fresh()->getAttributes();
        $quietEditor->body = 'Синтетическая подмена из старого редактора';
        $this->reject(fn () => $quietEditor->saveQuietly());
        $this->reject(fn () => $deletingEditor->deleteQuietly());
        $this->assertSame($original, $published->fresh()->getAttributes());
        $this->assertTrue(DocumentRevisions::matchesContentHash($published->fresh()));
        $this->getJson("/api/v1/documents/{$published->id}/revision")->assertOk()
            ->assertJsonPath('document.body', $draft->body)
            ->assertJsonPath('document.content_sha256', $published->content_sha256);
    }

    public function test_filament_edit_commits_draft_content_and_file_before_explicit_publication(): void
    {
        $draft = $this->legal();
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => $this->category, 'pageClass' => EditDocumentCategory::class])
            ->callTableAction('edit', $draft, data: [
                'title' => 'Изменённый черновик', 'sort_order' => 3, 'document_kind' => 'offer',
                'body' => 'Синтетический изменённый текст',
                'file' => [\Illuminate\Http\UploadedFile::fake()->createWithContent('synthetic.pdf', "%PDF-1.4\n%%EOF\n")],
            ])->assertHasNoTableActionErrors();
        $draft->refresh();
        $this->assertSame('Синтетический изменённый текст', $draft->body);
        $this->assertFalse($draft->sealed);
        $this->assertNotNull($draft->file());
        $this->assertSame("%PDF-1.4\n%%EOF\n", Storage::disk('local')->get($draft->file()->getPathRelativeToRoot()));
        $this->getJson("/api/v1/documents/{$draft->id}/revision")->assertNotFound();
        $published = app(DocumentRevisions::class)->publish($draft, $this->admin);
        $this->assertTrue(DocumentRevisions::matchesContentHash($published->fresh()));
        $this->assertSame(hash('sha256', "%PDF-1.4\n%%EOF\n"), $published->file_sha256);
        $this->getJson("/api/v1/documents/{$draft->id}/revision")->assertOk()
            ->assertJsonPath('document.body', 'Синтетический изменённый текст');
    }

    public function test_successor_preserves_archive_and_stale_sibling_cannot_be_published(): void
    {
        $revisions = app(DocumentRevisions::class);
        $first = $revisions->publish($this->legal(), $this->admin);
        $secondDraft = $revisions->draftFrom($first, $this->admin);
        $stale = $revisions->draftFrom($first, $this->admin);
        $secondDraft->update(['body' => 'Синтетическая редакция № 2']);
        $second = $revisions->publish($secondDraft, $this->admin);
        $this->assertSame(2, $second->revision);
        $this->assertSame($first->id, $second->supersedes_id);
        $this->assertNotNull($first->fresh()->archived_at);
        $this->assertNull($first->fresh()->current_key);
        $this->assertTrue($first->fresh()->is_published);
        $this->getJson('/api/v1/documents')->assertOk()
            ->assertJsonPath('categories.0.files.0.id', $second->id)
            ->assertJsonPath('categories.0.archived_files.0.id', $first->id);
        $this->getJson("/api/v1/documents/{$first->id}/revision")->assertOk()->assertJsonPath('document.body', 'Синтетический текст № 1');
        $this->reject(fn () => $revisions->publish($stale, $this->admin));
        $this->assertFalse($stale->fresh()->is_published);
        $this->assertSame($second->id, SiteDocument::where('current_key', 'legal:offer')->sole()->id);
    }

    public function test_pin_in_same_transaction_never_rewrites_history_or_infers_legacy_acceptance(): void
    {
        $service = app(LegalAcceptance::class);
        $revisions = app(DocumentRevisions::class);
        $first = $revisions->publish($this->legal(), $this->admin);
        $legacy = Order::factory()->create()->fresh();
        $this->reject(fn () => DB::transaction(fn () => $service->pin($legacy, 'offer', $first->id, $first->content_sha256, true)));
        $this->assertDatabaseCount('legal_document_acceptances', 0);

        [$order, $evidence] = DB::transaction(function () use ($service, $first): array {
            $order = Order::factory()->create();
            return [$order, $service->pin($order, 'offer', $first->id, $first->content_sha256, true)];
        });
        $this->assertSame($first->id, $evidence->document->id);
        $second = $revisions->draftFrom($first, $this->admin);
        $second->update(['body' => 'Новый текст']);
        $second = $revisions->publish($second, $this->admin);

        $replay = DB::transaction(fn () => $service->pin($order->fresh(), 'offer', $first->id, $first->content_sha256, true));
        $this->assertSame($evidence->id, $replay->id);
        $this->reject(fn () => DB::transaction(fn () => $service->pin($order, 'offer', $second->id, $second->content_sha256, true)));
        $oldOrderCount = Order::count();
        $this->reject(fn () => DB::transaction(fn () => $service->pin(Order::factory()->create(), 'offer', $first->id, $first->content_sha256, true)));
        $this->assertSame($oldOrderCount, Order::count());
        $this->reject(fn () => DB::transaction(fn () => $service->pin(Order::factory()->create(), 'offer', $second->id, $second->content_sha256, false)));
        $this->reject(fn () => DB::transaction(fn () => $service->pin(Order::factory()->create(), 'offer', $second->id, str_repeat('0', 64), true)));
        $this->reject(fn () => $evidence->update(['content_sha256' => str_repeat('0', 64)]));
        $revisions->withdraw($first, $this->admin);
        $this->getJson("/api/v1/documents/{$first->id}/revision")->assertNotFound();
        $this->assertSame($first->content_sha256, LegalDocumentAcceptance::sole()->content_sha256);
        $this->assertDatabaseHas('site_documents', ['id' => $first->id, 'sealed' => true]);
    }

    public function test_published_file_is_immutable_and_hash_verified_on_download(): void
    {
        $draft = $this->category->documents()->create(['title' => 'Файл']);
        $draft->addMediaFromString("%PDF-1.4\n%%EOF\n")->usingFileName('original.pdf')->toMediaCollection('file', 'local');
        $published = app(DocumentRevisions::class)->publish($draft, $this->admin);
        $original = $published->file();
        $path = $original->getPathRelativeToRoot();
        $this->assertSame(hash('sha256', "%PDF-1.4\n%%EOF\n"), $published->file_sha256);
        $this->reject(fn () => $published->fresh()->addMediaFromString("%PDF-1.4\nother\n%%EOF\n")->usingFileName('replacement.pdf')->toMediaCollection('file', 'local'));
        $this->reject(fn () => $original->delete());
        Storage::disk('local')->assertExists($path);
        $this->get("/api/v1/documents/{$published->id}/download")->assertOk()->assertDownload('original.pdf');
        Storage::disk('local')->put($path, '%PDF-1.4 altered');
        $this->get("/api/v1/documents/{$published->id}/view")->assertNotFound();
    }

    public function test_registry_link_is_for_explicit_product_only_and_not_a_generic_register(): void
    {
        $product = Product::factory()->create(['state' => 'active']);
        $other = Product::factory()->create(['state' => 'active']);
        $draft = $this->category->documents()->create([
            'title' => 'Синтетическая декларация', 'document_kind' => 'declaration',
            'registration_number' => 'TEST-ONLY-000', 'registry_url' => 'https://pub.fsa.gov.ru/rds/declaration',
            'applicable_product_ids' => [(string) $product->id], 'valid_until' => '2027-01-01',
        ]);
        $draft->addMediaFromString("%PDF-1.4\n%%EOF\n")->usingFileName('synthetic.pdf')->toMediaCollection('file', 'local');
        $this->reject(fn () => app(DocumentRevisions::class)->publish($draft, $this->admin));
        $draft->update(['registry_url' => 'https://pub.fsa.gov.ru/rds/declaration/view/123/common']);
        $published = app(DocumentRevisions::class)->publish($draft, $this->admin);
        $this->getJson("/api/v1/documents/products/{$product->id}/conformity")->assertOk()
            ->assertJsonCount(1, 'documents')->assertJsonPath('documents.0.id', $published->id)
            ->assertJsonPath('documents.0.registry_url', $published->registry_url);
        $this->getJson("/api/v1/documents/products/{$other->id}/conformity")->assertOk()->assertJsonCount(0, 'documents');
        $this->category->update(['is_published' => false]);
        $this->getJson("/api/v1/documents/products/{$product->id}/conformity")->assertOk()->assertJsonCount(0, 'documents');
    }

    public function test_role_cannot_publish_and_relation_manager_requires_explicit_action(): void
    {
        $draft = $this->legal();
        $editor = User::factory()->create();
        $editor->assignRole(Role::findOrCreate('editor', 'web'));
        try {
            app(DocumentRevisions::class)->publish($draft, $editor);
            $this->fail('Editor may not publish documents');
        } catch (AuthorizationException) {
            $this->assertFalse($draft->fresh()->is_published);
        }
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => $this->category, 'pageClass' => EditDocumentCategory::class])
            ->assertSuccessful()
            ->assertCanSeeTableRecords([$draft])
            ->callTableAction('publishRevision', $draft)
            ->assertHasNoTableActionErrors();
        $this->assertTrue($draft->fresh()->sealed);
    }
}
