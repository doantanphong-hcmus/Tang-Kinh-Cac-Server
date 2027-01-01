<?php

declare(strict_types=1);

namespace Tests\Feature\Articles;

use App\Models\Article;
use App\Models\ArticleImage;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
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

    private static function words(int $count): string
    {
        return trim(str_repeat('chữ ', $count));
    }
}
