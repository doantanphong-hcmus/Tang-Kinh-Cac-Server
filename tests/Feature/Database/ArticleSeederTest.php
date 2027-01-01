<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Actions\Articles\ParseArticleMarkup;
use App\Models\Article;
use App\Models\ArticleImage;
use App\Models\User;
use Database\Seeders\ArticleSeeder;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\CommunitySeeder;
use Database\Seeders\CommunityTopicSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class ArticleSeederTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_it_replaces_articles_with_the_fixed_demo_set(): void
    {
        config()->set('seeding.demo_password_hash', Hash::make('12345678'));
        Storage::fake('community');
        $oldArticle = Article::factory()->create();
        $this->seed([UserSeeder::class, CatalogSeeder::class, CommunityTopicSeeder::class, CommunitySeeder::class]);

        $this->seed(ArticleSeeder::class);
        $this->seed(ArticleSeeder::class);

        $this->assertModelMissing($oldArticle);
        $this->assertSame(14, Article::query()->count());
        $this->assertSame(4, Article::query()->where('is_featured', true)->count());
        $this->assertSame(0, Article::query()->whereNull('cover_image_id')->count());
        $this->assertTrue(Article::query()->get()->every(fn (Article $article): bool => (new ParseArticleMarkup)->handle($article->body)['words'] >= 50));
        foreach (ArticleImage::query()->pluck('name') as $name) {
            $this->assertStringStartsWith("\x89PNG", (string) Storage::disk('community')->get("articles/{$name}"));
        }

        Sanctum::actingAs(User::query()->where('email', 'reader@example.test')->sole());
        $this->getJson('/api/v1/articles/writers?q=lam%20khe')->assertJsonPath('data.0.full_name', 'Lâm Khê')->assertJsonPath('data.0.is_following', true);
        $tayDuKy = $this->getJson('/api/v1/articles/search?q=duong%20thinh')->assertJsonCount(1, 'data')->json('data.0.id');
        $this->getJson("/api/v1/articles/{$tayDuKy}/comments")
            ->assertJsonPath('data.*.like_count', [41, 12, 1, 5, 0])
            ->assertJsonPath('data.*.dislike_count', [9, 1, 0, 7, 4]);
        $this->getJson('/api/v1/articles/following')->assertJsonPath('meta.total', 7);
    }
}
