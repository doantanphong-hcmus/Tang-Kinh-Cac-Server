<?php

declare(strict_types=1);

namespace Tests\Feature\Articles;

use App\Models\Article;
use App\Models\ArticleComment;
use App\Models\ArticleImage;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class ArticleApiTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_article_endpoints_require_a_token(): void
    {
        $this->getJson('/api/v1/articles')->assertUnauthorized();
        $this->getJson('/api/v1/articles/writers/suggested')->assertUnauthorized();
    }

    public function test_feed_is_newest_first_and_includes_own_and_featured_articles(): void
    {
        $viewer = User::factory()->create();
        $older = Article::factory()->featured()->create(['published_at' => now()->subDay()]);
        $mine = Article::factory()->for($viewer, 'author')->create(['published_at' => now()]);
        Sanctum::actingAs($viewer);

        $this->getJson('/api/v1/articles?per_page=1')
            ->assertOk()
            ->assertJsonPath('data.0.id', $mine->id)
            ->assertJsonPath('data.0.is_mine', true)
            ->assertJsonPath('data.0.author.is_following', false)
            ->assertJsonPath('data.0.progress_percent', 0)
            ->assertJsonMissingPath('data.0.body')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.last_page', 2);

        $this->getJson('/api/v1/articles?page=2&per_page=1')->assertJsonPath('data.0.id', $older->id);
        $this->getJson('/api/v1/articles?per_page=51')->assertUnprocessable();
    }

    public function test_featured_lists_at_most_ten_without_pagination(): void
    {
        Article::factory()->featured()->count(11)->create();
        Article::factory()->create();
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/articles/featured')->assertOk()->assertJsonCount(10, 'data')->assertJsonMissingPath('meta');
    }

    public function test_following_feed_shows_only_followed_writers(): void
    {
        $viewer = User::factory()->create();
        $followed = User::factory()->create();
        DB::table('community_follows')->insert(['follower_id' => $viewer->id, 'followed_id' => $followed->id, 'created_at' => now()]);
        $expected = Article::factory()->for($followed, 'author')->create();
        Article::factory()->for($viewer, 'author')->create();
        Article::factory()->create();
        Sanctum::actingAs($viewer);

        $this->getJson('/api/v1/articles/following')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $expected->id)
            ->assertJsonPath('data.0.author.is_following', true);
    }

    public function test_search_ignores_case_and_accents_across_title_body_and_author(): void
    {
        $lamKhe = User::factory()->create(['full_name' => 'Lâm Khê']);
        $byAuthor = Article::factory()->for($lamKhe, 'author')->create(['title' => 'Mùa mưa', 'plain_text' => 'Không liên quan.']);
        $byBody = Article::factory()->create(['title' => 'Tây Du Ký', 'plain_text' => 'Con đường thỉnh kinh dài mười bốn năm.']);
        Article::factory()->create(['title' => 'Khác', 'plain_text' => 'Không khớp.']);
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/articles/search?q=lam%20khe')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $byAuthor->id);
        $this->getJson('/api/v1/articles/search?q=DUONG%20THINH')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $byBody->id);
        $this->getJson('/api/v1/articles/search?q=100%25')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/articles/search?q=a')->assertUnprocessable()->assertJsonStructure(['error' => ['fields' => ['q']]]);
    }

    public function test_writer_search_and_suggestions(): void
    {
        $viewer = User::factory()->create();
        $lamKhe = User::factory()->create(['full_name' => 'Lâm Khê', 'username' => 'lamkhe']);
        $busy = User::factory()->create();
        $followed = User::factory()->create();
        User::factory()->create(['full_name' => 'Lâm Không Viết']);
        Article::factory()->for($lamKhe, 'author')->create();
        Article::factory()->for($busy, 'author')->count(3)->create();
        Article::factory()->for($followed, 'author')->count(5)->create();
        Article::factory()->for($viewer, 'author')->count(9)->create();
        DB::table('community_follows')->insert(['follower_id' => $viewer->id, 'followed_id' => $followed->id, 'created_at' => now()]);
        Sanctum::actingAs($viewer);

        $this->getJson('/api/v1/articles/writers?q=lam%20khe')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0', [
                'id' => $lamKhe->id,
                'username' => 'lamkhe',
                'full_name' => 'Lâm Khê',
                'avatar_url' => null,
                'article_count' => 1,
                'is_following' => false,
            ]);

        $this->getJson('/api/v1/articles/writers/suggested')
            ->assertOk()
            ->assertJsonPath('data.*.id', [$busy->id, $lamKhe->id])
            ->assertJsonPath('meta.total', 2);
    }

    public function test_detail_lists_body_images_and_counts_only_visible_comments(): void
    {
        $viewer = User::factory()->create();
        $article = Article::factory()->create(['body' => "Mở đầu.\n![Ảnh](used.png)", 'subtitle' => '']);
        $cover = ArticleImage::factory()->create(['owner_id' => $article->author_id, 'article_id' => $article->id, 'name' => 'cover.png']);
        $article->update(['cover_image_id' => $cover->id]);
        ArticleImage::factory()->create(['owner_id' => $article->author_id, 'article_id' => $article->id, 'name' => 'used.png']);
        ArticleComment::factory()->for($article)->count(2)->create();
        ArticleComment::factory()->for($article)->create(['hidden_at' => now()]);
        $reported = ArticleComment::factory()->for($article)->create();
        DB::table('article_comment_reports')->insert(['comment_id' => $reported->id, 'reporter_id' => $viewer->id, 'reason' => 'spam', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('article_progress')->insert(['user_id' => $viewer->id, 'article_id' => $article->id, 'percent' => 40, 'updated_at' => now()]);
        Sanctum::actingAs($viewer);

        $response = $this->getJson("/api/v1/articles/{$article->id}")
            ->assertOk()
            ->assertJsonPath('data.subtitle', '')
            ->assertJsonPath('data.comment_count', 2)
            ->assertJsonPath('data.progress_percent', 40)
            ->assertJsonPath('data.cover_image.name', 'cover.png')
            ->assertJsonPath('data.images.*.name', ['used.png']);
        $this->assertStringStartsWith('http', $response->json('data.images.0.url'));

        $this->getJson('/api/v1/articles/999999')->assertNotFound();
    }

    public function test_progress_keeps_the_latest_value(): void
    {
        $viewer = User::factory()->create();
        $article = Article::factory()->create();
        Sanctum::actingAs($viewer);

        $this->putJson("/api/v1/me/article-progress/{$article->id}", ['percent' => 80])->assertNoContent();
        $this->putJson("/api/v1/me/article-progress/{$article->id}", ['percent' => 30])->assertNoContent();
        $this->putJson("/api/v1/me/article-progress/{$article->id}", ['percent' => 101])->assertUnprocessable();

        $this->assertSame(30, (int) DB::table('article_progress')->where('user_id', $viewer->id)->value('percent'));
        $this->getJson("/api/v1/articles/{$article->id}")->assertJsonPath('data.progress_percent', 30);
    }

    public function test_image_upload_returns_a_signed_link_that_loads_without_a_token(): void
    {
        Storage::fake('community');
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/v1/article-images', [
            'image' => new UploadedFile(base_path('tests/Fixtures/sample.jpg'), 'sample.jpg', 'image/jpeg', null, true),
        ])->assertCreated()->assertJsonPath('data.mime_type', 'image/jpeg');

        $name = $response->json('data.name');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+\.(jpg|png|webp)$/', $name);
        Storage::disk('community')->assertExists("articles/{$name}");

        $this->app['auth']->forgetGuards();
        $path = (string) parse_url($response->json('data.url'), PHP_URL_PATH).'?'.parse_url($response->json('data.url'), PHP_URL_QUERY);
        $image = $this->get($path)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertStringContainsString('max-age=86400', (string) $image->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $image->headers->get('Cache-Control'));

        $this->getJson("/api/v1/article-images/{$name}")->assertForbidden()->assertJsonPath('error.code', 'INVALID_MEDIA_SIGNATURE');
    }

    public function test_image_upload_is_capped_at_twenty_unattached_images(): void
    {
        Storage::fake('community');
        $user = User::factory()->create();
        ArticleImage::factory()->count(20)->create(['owner_id' => $user->id]);
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/article-images', [
            'image' => new UploadedFile(base_path('tests/Fixtures/sample.jpg'), 'sample.jpg', 'image/jpeg', null, true),
        ])->assertUnprocessable()->assertJsonStructure(['error' => ['fields' => ['image']]]);

        $this->postJson('/api/v1/article-images', [
            'image' => UploadedFile::fake()->create('document.pdf', 100, 'application/pdf'),
        ])->assertUnprocessable();
    }

    public function test_prune_removes_stale_unattached_article_images(): void
    {
        Storage::fake('community');
        $stale = ArticleImage::factory()->create(['created_at' => now()->subDays(2)]);
        $fresh = ArticleImage::factory()->create();
        $attached = ArticleImage::factory()->create(['article_id' => Article::factory(), 'created_at' => now()->subDays(2)]);
        Storage::disk('community')->put($stale->storagePath(), 'x');

        $this->artisan('community:prune-images')->assertSuccessful();

        $this->assertModelMissing($stale);
        $this->assertModelExists($fresh);
        $this->assertModelExists($attached);
        Storage::disk('community')->assertMissing($stale->storagePath());
    }
}
