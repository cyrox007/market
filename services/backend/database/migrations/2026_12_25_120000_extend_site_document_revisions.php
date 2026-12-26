<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_documents', function (Blueprint $table) {
            $table->string('document_kind', 40)->default('general')->index();
            $table->string('series_key', 80)->nullable();
            $table->unsignedInteger('revision')->nullable();
            $table->foreignId('supersedes_id')->nullable()->constrained('site_documents')->restrictOnDelete();
            $table->string('current_key', 80)->nullable()->unique();
            $table->boolean('sealed')->default(false);
            $table->timestamp('published_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->longText('body')->nullable();
            $table->json('organization_snapshot')->nullable();
            $table->char('content_sha256', 64)->nullable();
            $table->unsignedBigInteger('sealed_media_id')->nullable();
            $table->char('file_sha256', 64)->nullable();
            $table->string('registration_number', 120)->nullable();
            $table->string('registry_url', 1024)->nullable();
            $table->date('valid_from')->nullable();
            $table->date('valid_until')->nullable();
            $table->json('applicable_product_ids')->nullable();
            $table->unique(['series_key', 'revision']);
        });

        // Existing published files remain at their URLs. Do not invent a publication
        // date, version number, approval actor or evidence of historical acceptance.
        DB::table('site_documents')->where('is_published', true)->orderBy('id')->chunkById(100, function ($rows): void {
            foreach ($rows as $row) {
                $key = 'document:'.$row->id;
                DB::table('site_documents')->where('id', $row->id)->update([
                    'series_key' => $key, 'current_key' => $key, 'sealed' => true,
                ]);
            }
        });

        Schema::create('legal_document_acceptances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_document_id')->constrained()->restrictOnDelete();
            $table->string('subject_type', 24);
            $table->unsignedBigInteger('subject_id');
            $table->string('purpose', 40);
            $table->char('content_sha256', 64);
            // Required UTC dates are supplied by the application; DATETIME avoids
            // legacy MySQL 5.7 implicit TIMESTAMP defaults and ON UPDATE behavior.
            $table->dateTime('accepted_at');
            $table->unique(['subject_type', 'subject_id', 'purpose'], 'legal_document_acceptance_subject_purpose_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('site_documents')->whereNotNull('published_at')->exists() || DB::table('legal_document_acceptances')->exists()) {
            throw new RuntimeException('Rollback would erase published document revision/acceptance evidence.');
        }
        Schema::dropIfExists('legal_document_acceptances');
        Schema::table('site_documents', function (Blueprint $table) {
            $table->dropForeign(['supersedes_id']);
            $table->dropForeign(['published_by']);
            $table->dropUnique(['current_key']);
            $table->dropUnique(['series_key', 'revision']);
            $table->dropIndex(['document_kind']);
            $table->dropColumn([
                'document_kind', 'series_key', 'revision', 'supersedes_id', 'current_key', 'sealed',
                'published_at', 'archived_at', 'published_by', 'body', 'organization_snapshot',
                'content_sha256', 'sealed_media_id', 'file_sha256', 'registration_number', 'registry_url',
                'valid_from', 'valid_until', 'applicable_product_ids',
            ]);
        });
    }
};
