<?php

declare(strict_types=1);

namespace Tests\Feature\Articles;

use App\Models\Article;
use App\Models\ArticleComment;
use App\Models\ArticleImage;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ArticlePublishApiTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_publishing_attaches_images_and_returns_the_detail(): void
    {
        $author = User::factory()->create();
        ArticleImage::factory()->create(['owner_id' => $author->id, 'name' => 'body.png']);
        ArticleImage::factory()->create(['owner_id' => $author->id, 'name' => 'cover.jpg']);
        Sanctum::actingAs($author);

        $response = $this->postJson('/api/v1/articles', [
            'title' => '  Một tiêu đề đủ dài  ',
            'body' => self::words(60)."\n![Chú thích](body.png)",
            'cover_image' => 'cover.jpg',
        ])->assertCreated()
            ->assertJsonPath('data.title', 'Một tiêu đề đủ dài')
            ->assertJsonPath('data.subtitle', '')
            ->assertJsonPath('data.reading_minutes', 1)
            ->assertJsonPath('data.is_mine', true)
            ->assertJsonPath('data.cover_image.name', 'cover.jpg')
            ->assertJsonPath('data.images.*.name', ['body.png'])
            ->assertJsonPath('data.comment_count', 0);

        $article = Article::query()->findOrFail($response->json('data.id'));
        $this->assertStringEndsWith('Chú thích', $article->plain_text);
        $this->assertSame(2, ArticleImage::query()->where('article_id', $article->id)->count());
    }

    public function test_the_same_idempotency_key_returns_the_first_article(): void
    {
        $author = User::factory()->create();
        Sanctum::actingAs($author);
        $payload = ['title' => 'Bài viết thử nghiệm', 'body' => self::words(50)];

        $first = $this->postJson('/api/v1/articles', $payload, ['Idempotency-Key' => 'abc'])->assertCreated();
        $second = $this->postJson('/api/v1/articles', [...$payload, 'title' => 'Tiêu đề khác hẳn'], ['Idempotency-Key' => 'abc'])->assertCreated();
        $this->postJson('/api/v1/articles', $payload)->assertCreated();

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame('Bài viết thử nghiệm', $second->json('data.title'));
        $this->assertSame(2, Article::query()->count());

        Sanctum::actingAs(User::factory()->create());
        $this->assertNotSame($first->json('data.id'), $this->postJson('/api/v1/articles', $payload, ['Idempotency-Key' => 'abc'])->json('data.id'));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('invalidArticles')]
    public function test_invalid_articles_are_rejected_on_the_right_field(array $overrides, string $field): void
    {
        $author = User::factory()->create();
        ArticleImage::factory()->create(['owner_id' => $author->id, 'name' => 'mine.png']);
        ArticleImage::factory()->create(['name' => 'theirs.png']);
        ArticleImage::factory()->create(['owner_id' => $author->id, 'name' => 'used.png', 'article_id' => Article::factory()]);
        Sanctum::actingAs($author);

        $this->postJson('/api/v1/articles', [...['title' => 'Tiêu đề hợp lệ', 'body' => self::words(50)], ...$overrides])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['fields' => [$field]]]);

        $this->assertSame(1, Article::query()->count());
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidArticles(): array
    {
        return [
            'short title' => [['title' => '  ngắn  '], 'title'],
            'long title' => [['title' => str_repeat('a', 201)], 'title'],
            'long subtitle' => [['subtitle' => str_repeat('a', 301)], 'subtitle'],
            'too few words' => [['body' => self::words(49)], 'body'],
            'too long body' => [['body' => str_repeat('chữ ', 12501)], 'body'],
            'unknown image' => [['body' => self::words(50)."\n![x](nope.png)"], 'body'],
            'someone else\'s image' => [['body' => self::words(50)."\n![x](theirs.png)"], 'body'],
            'already used image' => [['body' => self::words(50)."\n![x](used.png)"], 'body'],
            'too many images' => [['body' => self::words(50)."\n".implode("\n", array_map(fn (int $i): string => "![x](i{$i}.png)", range(1, 21)))], 'body'],
            'cover not mine' => [['cover_image' => 'theirs.png'], 'cover_image'],
        ];
    }

    public function test_the_author_can_edit_reusing_attached_images_and_dropping_others(): void
    {
        $author = User::factory()->create();
        $article = Article::factory()->for($author, 'author')->featured()->create(['subtitle' => 'Phụ đề cũ', 'published_at' => now()->subWeek()]);
        $kept = ArticleImage::factory()->create(['owner_id' => $author->id, 'article_id' => $article->id, 'name' => 'kept.png']);
        $cover = ArticleImage::factory()->create(['owner_id' => $author->id, 'article_id' => $article->id, 'name' => 'cover.png']);
        $new = ArticleImage::factory()->create(['owner_id' => $author->id, 'name' => 'new.png']);
        $article->update(['cover_image_id' => $cover->id]);
        $comment = ArticleComment::factory()->for($article)->create();
        $publishedAt = $article->fresh()?->published_at->toISOString();
        Sanctum::actingAs($author);

        $payload = ['title' => '  Tiêu đề đã sửa  ', 'body' => self::words(201)."\n![a](kept.png)\n![b](new.png)"];
        $this->patchJson("/api/v1/articles/{$article->id}", [...$payload, 'cover_image' => 'cover.png'])
            ->assertOk()
            ->assertJsonPath('data.title', 'Tiêu đề đã sửa')
            ->assertJsonPath('data.subtitle', '')
            ->assertJsonPath('data.reading_minutes', 2)
            ->assertJsonPath('data.cover_image.name', 'cover.png')
            ->assertJsonPath('data.images.*.name', ['kept.png', 'new.png'])
            ->assertJsonPath('data.is_featured', true)
            ->assertJsonPath('data.comment_count', 1)
            ->assertJsonPath('data.published_at', $publishedAt);

        $this->patchJson("/api/v1/articles/{$article->id}", [...$payload, 'body' => self::words(50)."\n![a](kept.png)"])
            ->assertOk()
            ->assertJsonPath('data.cover_image', null)
            ->assertJsonPath('data.images.*.name', ['kept.png']);

        $this->assertSame($article->id, $kept->fresh()?->article_id);
        $this->assertNull($cover->fresh()?->article_id);
        $this->assertNull($new->fresh()?->article_id);
        $this->assertModelExists($comment);
    }

    public function test_editing_rejects_invalid_content_and_images_of_other_articles(): void
    {
        $author = User::factory()->create();
        $article = Article::factory()->for($author, 'author')->create();
        ArticleImage::factory()->create(['owner_id' => $author->id, 'article_id' => Article::factory()->for($author, 'author'), 'name' => 'other.png']);
        Sanctum::actingAs($author);
        $url = "/api/v1/articles/{$article->id}";

        $this->patchJson($url, ['title' => 'Tiêu đề hợp lệ', 'body' => self::words(49)])->assertUnprocessable();
        $this->patchJson($url, ['title' => 'Tiêu đề hợp lệ', 'body' => self::words(50)."\n![x](other.png)"])
            ->assertUnprocessable()->assertJsonStructure(['error' => ['fields' => ['body']]]);
        $this->patchJson($url, ['title' => 'Tiêu đề hợp lệ', 'body' => self::words(50), 'cover_image' => 'other.png'])
            ->assertUnprocessable()->assertJsonStructure(['error' => ['fields' => ['cover_image']]]);

        $this->assertSame($article->title, $article->fresh()?->title);
    }

    public function test_deleting_removes_comments_images_and_files(): void
    {
        Storage::fake('community');
        $author = User::factory()->create();
        $article = Article::factory()->for($author, 'author')->create();
        $image = ArticleImage::factory()->create(['owner_id' => $author->id, 'article_id' => $article->id]);
        $article->update(['cover_image_id' => $image->id]);
        $unrelated = ArticleImage::factory()->create(['owner_id' => $author->id]);
        Storage::disk('community')->put($image->storagePath(), 'x');
        Storage::disk('community')->put($unrelated->storagePath(), 'x');
        $comment = ArticleComment::factory()->for($article)->create();
        Sanctum::actingAs($author);

        $this->deleteJson("/api/v1/articles/{$article->id}")->assertNoContent();

        $this->assertModelMissing($article);
        $this->assertModelMissing($comment);
        $this->assertModelMissing($image);
        Storage::disk('community')->assertMissing($image->storagePath());
        Storage::disk('community')->assertExists($unrelated->storagePath());
        $this->deleteJson("/api/v1/articles/{$article->id}")->assertNotFound();
        $this->patchJson("/api/v1/articles/{$article->id}", [])->assertNotFound();
    }

    public function test_only_the_author_can_edit_or_delete(): void
    {
        $article = Article::factory()->create();
        $url = "/api/v1/articles/{$article->id}";
        $this->patchJson($url, [])->assertUnauthorized();
        $this->deleteJson($url)->assertUnauthorized();
        Sanctum::actingAs(User::factory()->create());

        $this->patchJson($url, ['title' => 'Tiêu đề hợp lệ', 'body' => self::words(50)])->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');
        $this->patchJson($url, [])->assertForbidden();
        $this->deleteJson($url)->assertForbidden();

        $this->assertSame($article->title, $article->fresh()?->title);
    }

    private static function words(int $count): string
    {
        return trim(str_repeat('chữ ', $count));
    }
}
