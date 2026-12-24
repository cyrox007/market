<?php

namespace Tests\Feature;

use App\Models\Page\DocumentCategory;
use App\Models\Page\DocumentsPage;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DocumentsPageTest extends TestCase
{
    public function test_initial_placeholders_are_drafts_and_settings_are_returned(): void
    {
        $this->assertDatabaseCount('document_categories', 6);
        $this->assertDatabaseCount('site_documents', 24);
        $this->getJson('/api/v1/documents')->assertOk()
            ->assertJsonPath('page.hero_title', 'Документы')
            ->assertJsonCount(0, 'categories');
        DocumentsPage::current()->update(['hero_title' => 'Документы компании', 'email' => 'docs@example.com']);
        $this->getJson('/api/v1/documents')->assertOk()
            ->assertJsonPath('page.hero_title', 'Документы компании')
            ->assertJsonPath('page.email', 'docs@example.com');
    }

    public function test_only_published_files_are_listed_and_served(): void
    {
        Storage::fake('local');
        $category = DocumentCategory::query()->create([
            'title' => 'Тестовый раздел', 'sort_order' => 0, 'is_published' => true,
        ]);
        $document = $category->documents()->create(['title' => 'Документ PDF', 'is_published' => true]);
        $media = $document->addMediaFromString("%PDF-1.4\n%%EOF\n")
            ->usingFileName('document.pdf')->toMediaCollection('file', 'local');
        $draft = $category->documents()->create(['title' => 'Черновик', 'is_published' => false]);
        $draft->addMediaFromString("%PDF-1.4\n%%EOF\n")
            ->usingFileName('draft.pdf')->toMediaCollection('file', 'local');
        $empty = $category->documents()->create(['title' => 'Без файла', 'is_published' => true]);

        $this->getJson('/api/v1/documents')->assertOk()
            ->assertJsonCount(1, 'categories')
            ->assertJsonCount(1, 'categories.0.files')
            ->assertJsonPath('categories.0.files.0.id', $document->id)
            ->assertJsonPath('categories.0.files.0.format', 'PDF')
            ->assertJsonPath('categories.0.files.0.size_bytes', $media->size)
            ->assertJsonPath('categories.0.files.0.can_preview', true);

        $this->get("/api/v1/documents/{$document->id}/view")->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'inline; filename=document.pdf');
        $this->get("/api/v1/documents/{$document->id}/download")->assertOk()
            ->assertDownload('document.pdf');
        $this->get("/api/v1/documents/{$draft->id}/download")->assertNotFound();
        $this->get("/api/v1/documents/{$empty->id}/view")->assertNotFound();

        $document->update(['is_published' => false]);
        $this->get("/api/v1/documents/{$document->id}/download")->assertNotFound();
        $document->update(['is_published' => true]);
        $category->update(['is_published' => false]);
        $this->getJson('/api/v1/documents')->assertJsonCount(0, 'categories');
        $this->get("/api/v1/documents/{$document->id}/view")->assertNotFound();
    }

    public function test_document_management_is_admin_only(): void
    {
        $editor = User::factory()->create();
        $editor->assignRole(Role::findOrCreate('editor', 'web'));
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $this->assertFalse(Gate::forUser($editor)->allows('update', DocumentsPage::current()));
        $this->assertTrue(Gate::forUser($admin)->allows('update', DocumentsPage::current()));
        $category = DocumentCategory::firstOrFail();
        $this->assertFalse(Gate::forUser($admin)->allows('delete', $category));
    }
}
