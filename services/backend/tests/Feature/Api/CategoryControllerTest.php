<?php

namespace Tests\Feature\Api;

use App\Models\Product\Category;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategoryControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_list_categories(): void
    {
        Category::factory()->count(5)->create([
            'parent_id' => null,
            'is_active' => true,
        ]);

        $response = $this->getJson('/api/v1/categories');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    '*' => ['id', 'name', 'slug', 'products_count'],
                ],
            ]);
    }

    public function test_can_get_category_details(): void
    {
        $category = Category::factory()->create([
            'slug' => 'test-category',
            'is_active' => true,
        ]);

        $response = $this->getJson("/api/v1/categories/{$category->slug}");

        $response->assertStatus(200)
            ->assertJsonStructure([
                'category' => [
                    'id',
                    'name',
                    'slug',
                    'products_count',
                ],
            ]);
    }

    public function test_popular_title_is_saved_and_returned_in_category_details(): void
    {
        $category = Category::factory()->create([
            'popular_title' => 'Популярные системы хранения',
        ]);

        $this->assertSame('Популярные системы хранения', $category->fresh()->popular_title);
        $this->getJson("/api/v1/categories/{$category->slug}")
            ->assertOk()
            ->assertJsonPath('category.popular_title', 'Популярные системы хранения');
    }

    public function test_unfilled_popular_title_is_returned_as_null(): void
    {
        $category = Category::factory()->create();

        $this->getJson("/api/v1/categories/{$category->slug}")
            ->assertOk()
            ->assertJsonPath('category.popular_title', null);
    }

    public function test_popular_title_can_be_updated_and_cleared(): void
    {
        $category = Category::factory()->create(['popular_title' => 'Подборка']);
        $this->getJson("/api/v1/categories/{$category->slug}")
            ->assertOk()->assertJsonPath('category.popular_title', 'Подборка');

        $category->update(['popular_title' => 'Популярные диваны']);
        $this->getJson("/api/v1/categories/{$category->slug}")
            ->assertOk()->assertJsonPath('category.popular_title', 'Популярные диваны');

        $category->update(['popular_title' => null]);
        $this->getJson("/api/v1/categories/{$category->slug}")
            ->assertOk()->assertJsonPath('category.popular_title', null);
    }

    public function test_can_get_category_tree(): void
    {
        $parent = Category::factory()->create([
            'parent_id' => null,
            'is_active' => true,
        ]);

        Category::factory()->count(3)->create([
            'parent_id' => $parent->id,
            'is_active' => true,
        ]);

        $response = $this->getJson('/api/v1/categories/tree');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'tree' => [
                    '*' => [
                        'id',
                        'name',
                        'children',
                    ],
                ],
            ]);
    }
    public function test_html_description_has_plain_display_text_without_changing_original(): void
    {
        $html = '<p>Классические &amp; современные шкафы.</p><p>Вторая строка.</p>';
        $category = Category::factory()->create(['description' => $html]);

        $this->getJson("/api/v1/categories/{$category->slug}")
            ->assertOk()
            ->assertJsonPath('category.description', $html)
            ->assertJsonPath('category.description_text', "Классические & современные шкафы.\nВторая строка.");
    }

    public function test_encoded_paragraph_descriptions_keep_source_and_return_clean_display_text(): void
    {
        $source = '<p>Шкафы &amp; полки.</p><p>Вторая строка.</p>';
        foreach ([e($source), e(e($source)), '<p>'.e($source).'</p>'] as $description) {
            $category = Category::factory()->create(['description' => $description]);
            $this->getJson("/api/v1/categories/{$category->slug}")
                ->assertOk()
                ->assertJsonPath('category.description', $description)
                ->assertJsonPath('category.description_text', "Шкафы & полки.\nВторая строка.");
            $this->assertSame($description, $category->fresh()->description);
        }
    }

    public function test_plain_text_description_preserves_existing_title_and_body_contract(): void
    {
        $description = "Заголовок\nОбычный текст 100 &lt; 200";
        $category = Category::factory()->create(['description' => $description]);
        $this->getJson("/api/v1/categories/{$category->slug}")
            ->assertOk()
            ->assertJsonPath('category.description', $description)
            ->assertJsonPath('category.description_text', null);
    }
}
