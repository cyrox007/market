<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documents_pages', function (Blueprint $table) {
            $table->id();
            $table->string('hero_title');
            $table->text('hero_description')->nullable();
            $table->string('info_title')->nullable();
            $table->text('info_text')->nullable();
            $table->string('help_title')->nullable();
            $table->string('help_text')->nullable();
            $table->string('help_link_label')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->timestamps();
        });

        Schema::create('document_categories', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('icon')->default('file-text');
            $table->string('color')->default('red');
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_published')->default(true);
            $table->timestamps();
        });

        Schema::create('site_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_category_id')->constrained()->restrictOnDelete();
            $table->string('title');
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_published')->default(false);
            $table->timestamps();
        });

        $now = now();
        DB::table('documents_pages')->insert([
            'id' => 1,
            'hero_title' => 'Документы',
            'hero_description' => 'Вся необходимая документация в одном месте',
            'info_title' => 'Важная информация',
            'info_text' => 'Для просмотра PDF-файлов необходим Adobe Acrobat Reader или аналогичная программа.',
            'help_title' => 'Нужна помощь?',
            'help_text' => 'Не нашли нужный документ?',
            'help_link_label' => 'Свяжитесь с нами',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Переносим только названия из старой статической страницы: реальных файлов там не было.
        $categories = [
            ['Юридические документы', 'file-text', 'red', ['Политика конфиденциальности', 'Пользовательское соглашение', 'Договор оферты', 'Реквизиты компании']],
            ['Сертификаты и лицензии', 'award', 'yellow', ['Сертификат соответствия ГОСТ', 'Сертификат качества ISO 9001', 'Экологический сертификат', 'Пожарный сертификат']],
            ['Гарантийные документы', 'shield-check', 'green', ['Гарантийный талон', 'Условия гарантии', 'Инструкция по эксплуатации', 'Правила ухода за мебелью']],
            ['Каталоги и прайс-листы', 'book-open', 'red', ['Каталог мебели 2024', 'Прайс-лист', 'Акции и скидки', 'Новинки сезона']],
            ['Инструкции по сборке', 'wrench', 'yellow', ['Инструкция сборки диванов', 'Инструкция сборки шкафов', 'Инструкция сборки кроватей', 'Инструкция сборки столов']],
            ['Финансовые документы', 'file-chart-column', 'green', ['Образец договора купли-продажи', 'Образец акта приема-передачи', 'Условия рассрочки', 'Условия кредитования']],
        ];
        foreach ($categories as $index => [$title, $icon, $color, $documents]) {
            $id = DB::table('document_categories')->insertGetId([
                'title' => $title, 'icon' => $icon, 'color' => $color, 'sort_order' => $index,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach ($documents as $position => $title) {
                DB::table('site_documents')->insert([
                    'document_category_id' => $id, 'title' => $title, 'sort_order' => $position,
                    'is_published' => false, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('site_documents');
        Schema::dropIfExists('document_categories');
        Schema::dropIfExists('documents_pages');
    }
};
