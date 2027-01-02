<?php

declare(strict_types=1);

namespace Tests\Feature\Articles;

use App\Models\Article;
use App\Models\ArticleComment;
use App\Models\ArticleImage;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class ArticleVisibilityApiTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_the_author_can_hide_and_show_an_article_without_changing_anything_else(): void
    {
        $author = User::factory()->create();
        $reader = User::factory()->create();
        $article = Article::factory()->for($author, 'author')->featured()->create(['published_at' => now()->subWeek()]);
        $cover = ArticleImage::factory()->create(['owner_id' => $author->id, 'article_id' => $article->id]);
        $article->update(['cover_image_id' => $cover->id]);
        $comment = ArticleComment::factory()->for($article)->create();
        $url = "/api/v1/articles/{$article->id}";
        Sanctum::actingAs($reader);
        $this->putJson("/api/v1/me/article-progress/{$article->id}", ['percent' => 40])->assertNoContent();
        $before = $this->getJson($url)->assertOk()->assertJsonPath('data.visibility', 'public')->json('data');

        Sanctum::actingAs($author);
        $own = $this->getJson($url)->json('data');
        $hidden = $this->putJson("{$url}/visibility", ['visibility' => 'private'])->assertOk()->json('data');
        $this->assertSame([...$own, 'visibility' => 'private'], $hidden);

        Sanctum::actingAs($reader);
        $this->getJson($url)->assertNotFound();

        Sanctum::actingAs($author);
        $this->putJson("{$url}/visibility", ['visibility' => 'public'])->assertOk();

        Sanctum::actingAs($reader);
        $this->assertSame($before, $this->getJson($url)->assertOk()->json('data'));
        $this->getJson("{$url}/comments")->assertOk()->assertJsonPath('data.*.id', [$comment->id]);
    }

    public function test_visibility_can_be_chosen_when_publishing(): void
    {
        $author = User::factory()->create();
        $payload = ['title' => 'Đọc chậm mỗi ngày', 'body' => trim(str_repeat('chữ ', 50))];
        Sanctum::actingAs($author);

        foreach (['friends', null, '', ['private']] as $invalid) {
            $this->postJson('/api/v1/articles', [...$payload, 'visibility' => $invalid])
                ->assertUnprocessable()->assertJsonStructure(['error' => ['fields' => ['visibility']]]);
        }
        $this->assertSame(0, Article::query()->count());

        $default = $this->postJson('/api/v1/articles', $payload)
            ->assertCreated()->assertJsonPath('data.visibility', 'public')->json('data.id');
        $private = $this->postJson('/api/v1/articles', [...$payload, 'visibility' => 'private'])
            ->assertCreated()->assertJsonPath('data.visibility', 'private')->json('data.id');
        $this->patchJson("/api/v1/articles/{$private}", [...$payload, 'visibility' => 'public'])
            ->assertOk()->assertJsonPath('data.visibility', 'private');

        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/v1/articles/{$private}")->assertNotFound();
        $this->getJson('/api/v1/articles')->assertOk()->assertJsonPath('data.*.id', [$default]);
    }

    public function test_changing_visibility_checks_the_author_and_the_value(): void
    {
        $author = User::factory()->create();
        $public = Article::factory()->for($author, 'author')->create();
        $private = Article::factory()->for($author, 'author')->private()->create();
        $this->putJson("/api/v1/articles/{$public->id}/visibility", ['visibility' => 'private'])->assertUnauthorized();

        Sanctum::actingAs($author);
        foreach ([[], ['visibility' => null], ['visibility' => 'friends'], ['visibility' => ['private']]] as $payload) {
            $this->putJson("/api/v1/articles/{$public->id}/visibility", $payload)
                ->assertUnprocessable()->assertJsonStructure(['error' => ['fields' => ['visibility']]]);
        }

        Sanctum::actingAs(User::factory()->create());
        foreach ([['visibility' => 'public'], []] as $payload) {
            $this->putJson("/api/v1/articles/{$public->id}/visibility", $payload)->assertForbidden();
            $this->putJson("/api/v1/articles/{$private->id}/visibility", $payload)->assertNotFound();
        }

        $this->assertSame('public', $public->fresh()?->visibility);
        $this->assertSame('private', $private->fresh()?->visibility);
    }

    public function test_others_get_404_for_everything_on_a_private_article(): void
    {
        $reader = User::factory()->create();
        $article = Article::factory()->private()->create();
        $comment = ArticleComment::factory()->for($article)->create();
        $ownComment = ArticleComment::factory()->for($article)->for($reader, 'author')->create();
        $url = "/api/v1/articles/{$article->id}";
        Sanctum::actingAs($reader);

        $this->getJson($url)->assertNotFound();
        $this->patchJson($url, [])->assertNotFound();
        $this->deleteJson($url)->assertNotFound();
        $this->getJson("{$url}/comments")->assertNotFound();
        // Valid and invalid bodies answer alike, so validation never reveals that the article exists.
        foreach ([[], ['body' => 'Hay quá', 'value' => 1, 'reason' => 'spam', 'percent' => 10]] as $payload) {
            $this->postJson("{$url}/comments", $payload)->assertNotFound();
            $this->putJson("/api/v1/me/article-progress/{$article->id}", $payload)->assertNotFound();
            foreach ([$comment, $ownComment] as $target) {
                $this->putJson("/api/v1/article-comments/{$target->id}/vote", $payload)->assertNotFound();
                $this->postJson("/api/v1/article-comments/{$target->id}/reports", $payload)->assertNotFound();
            }
        }
        $this->deleteJson("/api/v1/article-comments/{$comment->id}/vote")->assertNotFound();

        $this->assertSame(2, $article->comments()->count());
        $this->assertSame(0, DB::table('article_comment_votes')->count());
        $this->assertSame(0, DB::table('article_comment_reports')->count());
        $this->assertSame(0, DB::table('article_progress')->count());
    }

    public function test_private_articles_are_left_out_of_lists_and_counts_for_others_only(): void
    {
        $author = User::factory()->create(['full_name' => 'Lâm Khê']);
        $secretive = User::factory()->create(['full_name' => 'Lâm Ẩn']);
        $reader = User::factory()->create();
        $reader->following()->attach([$author->id, $secretive->id]);
        $public = Article::factory()->for($author, 'author')->featured()->create(['published_at' => now()->subDay()]);
        $private = Article::factory()->for($author, 'author')->featured()->private()->create();
        Article::factory()->for($secretive, 'author')->featured()->private()->create();

        Sanctum::actingAs($reader);
        foreach (['', '/featured', '/following', '/search?q=lam'] as $list) {
            $this->getJson("/api/v1/articles{$list}")->assertOk()
                ->assertJsonPath('data.*.id', [$public->id])
                ->assertJsonPath('data.0.visibility', 'public')
                ->assertJsonPath('data.0.author.article_count', 1);
        }
        $this->getJson('/api/v1/articles/writers?q=lam')->assertOk()
            ->assertJsonPath('data.*.id', [$author->id])->assertJsonPath('data.0.article_count', 1);
        $reader->following()->detach();
        $this->getJson('/api/v1/articles/writers/suggested')->assertOk()->assertJsonPath('data.*.id', [$author->id]);

        Sanctum::actingAs($author);
        $this->getJson('/api/v1/articles')->assertOk()
            ->assertJsonPath('data.*.id', [$private->id, $public->id])
            ->assertJsonPath('data.0.visibility', 'private')
            ->assertJsonPath('data.0.author.article_count', 2);
    }

    public function test_the_author_can_still_use_edit_and_delete_a_private_article(): void
    {
        $author = User::factory()->create();
        $article = Article::factory()->for($author, 'author')->private()->create();
        $comment = ArticleComment::factory()->for($article)->create();
        $url = "/api/v1/articles/{$article->id}";
        Sanctum::actingAs($author);

        $this->getJson("{$url}/comments")->assertOk()->assertJsonPath('data.*.id', [$comment->id]);
        $this->putJson("/api/v1/article-comments/{$comment->id}/vote", ['value' => 1])->assertOk();
        $this->patchJson($url, ['title' => 'Tiêu đề đã sửa', 'body' => trim(str_repeat('chữ ', 50))])
            ->assertOk()->assertJsonPath('data.visibility', 'private');
        $this->deleteJson($url)->assertNoContent();
    }
}
