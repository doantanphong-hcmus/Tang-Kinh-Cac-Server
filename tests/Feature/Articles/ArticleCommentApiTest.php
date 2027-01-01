<?php

declare(strict_types=1);

namespace Tests\Feature\Articles;

use App\Models\Article;
use App\Models\ArticleComment;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class ArticleCommentApiTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_comments_rank_own_first_then_by_wilson_score(): void
    {
        $viewer = User::factory()->create();
        $article = Article::factory()->create();
        $ranked = [];
        foreach ([[41, 9], [12, 1], [1, 0], [5, 7], [0, 4]] as $index => [$likes, $dislikes]) {
            $ranked["{$likes}/{$dislikes}"] = ArticleComment::factory()->for($article)->votes($likes, $dislikes)
                ->create(['created_at' => now()->subMinutes(10 - $index)])->id;
        }
        $olderMine = ArticleComment::factory()->for($article)->for($viewer, 'author')->create(['created_at' => now()->subHour()]);
        $newerMine = ArticleComment::factory()->for($article)->for($viewer, 'author')->create(['created_at' => now()->subMinute()]);
        Sanctum::actingAs($viewer);

        $this->getJson("/api/v1/articles/{$article->id}/comments")
            ->assertOk()
            ->assertJsonPath('data.*.id', [$newerMine->id, $olderMine->id, ...array_values($ranked)])
            ->assertJsonPath('data.0.is_mine', true)
            ->assertJsonPath('data.2.my_vote', 0)
            ->assertJsonPath('meta.total', 7);

        $this->putJson("/api/v1/article-comments/{$ranked['5/7']}/vote", ['value' => 1])
            ->assertOk()
            ->assertJsonPath('data.like_count', 6)
            ->assertJsonPath('data.my_vote', 1);

        $this->getJson("/api/v1/articles/{$article->id}/comments")
            ->assertJsonPath('data.*.id', [$newerMine->id, $olderMine->id, $ranked['41/9'], $ranked['12/1'], $ranked['5/7'], $ranked['1/0'], $ranked['0/4']]);
    }

    public function test_writing_a_comment(): void
    {
        $article = Article::factory()->create();
        Sanctum::actingAs(User::factory()->create());

        $this->postJson("/api/v1/articles/{$article->id}/comments", ['body' => '  Hay quá!  '])
            ->assertCreated()
            ->assertJsonPath('data.body', 'Hay quá!')
            ->assertJsonPath('data.article_id', $article->id)
            ->assertJsonPath('data.like_count', 0)
            ->assertJsonPath('data.is_mine', true);

        $this->postJson("/api/v1/articles/{$article->id}/comments", ['body' => str_repeat('a', 1001)])->assertUnprocessable();
        $this->postJson("/api/v1/articles/{$article->id}/comments", ['body' => '   '])->assertUnprocessable();
    }

    public function test_votes_are_idempotent_switchable_and_removable(): void
    {
        $comment = ArticleComment::factory()->votes(3, 2)->create();
        Sanctum::actingAs(User::factory()->create());
        $url = "/api/v1/article-comments/{$comment->id}/vote";

        $this->putJson($url, ['value' => 1])->assertOk()->assertJsonPath('data.like_count', 4);
        $this->putJson($url, ['value' => 1])->assertOk()->assertJsonPath('data.like_count', 4);
        $this->putJson($url, ['value' => -1])->assertOk()
            ->assertJsonPath('data.like_count', 3)->assertJsonPath('data.dislike_count', 3)->assertJsonPath('data.my_vote', -1);
        $this->deleteJson($url)->assertOk()->assertJsonPath('data.dislike_count', 2)->assertJsonPath('data.my_vote', 0);
        $this->deleteJson($url)->assertOk()->assertJsonPath('data.dislike_count', 2);
        $this->putJson($url, ['value' => 2])->assertUnprocessable();

        $this->assertEqualsWithDelta(ArticleComment::wilsonScore(3, 2), $comment->fresh()?->score, 0.000001);
    }

    public function test_own_comments_cannot_be_voted_or_reported_and_hidden_ones_are_missing(): void
    {
        $viewer = User::factory()->create();
        $own = ArticleComment::factory()->for($viewer, 'author')->create();
        $hidden = ArticleComment::factory()->create(['hidden_at' => now()]);
        Sanctum::actingAs($viewer);

        $this->putJson("/api/v1/article-comments/{$own->id}/vote", ['value' => 1])->assertUnprocessable();
        $this->postJson("/api/v1/article-comments/{$own->id}/reports", ['reason' => 'spam'])->assertUnprocessable();
        $this->putJson("/api/v1/article-comments/{$hidden->id}/vote", ['value' => 1])->assertNotFound();
        $this->deleteJson("/api/v1/article-comments/{$hidden->id}/vote")->assertNotFound();
        $this->postJson("/api/v1/article-comments/{$hidden->id}/reports", ['reason' => 'spam'])->assertNotFound();
    }

    public function test_reports_replace_earlier_ones_hide_for_the_reporter_and_hide_for_all_at_five(): void
    {
        $comment = ArticleComment::factory()->create();
        $reporter = User::factory()->create();
        Sanctum::actingAs($reporter);
        $url = "/api/v1/article-comments/{$comment->id}/reports";

        $this->postJson($url, ['reason' => 'other'])->assertUnprocessable()->assertJsonStructure(['error' => ['fields' => ['detail']]]);
        $this->postJson($url, ['reason' => 'rude'])->assertUnprocessable();
        $this->postJson($url, ['reason' => 'spam'])->assertNoContent();
        $this->postJson($url, ['reason' => 'other', 'detail' => 'Quảng cáo'])->assertNoContent();

        $this->assertSame(['other', 'Quảng cáo'], array_values((array) DB::table('article_comment_reports')->select('reason', 'detail')->sole()));
        $this->getJson("/api/v1/articles/{$comment->article_id}/comments")->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/articles/{$comment->article_id}")->assertJsonPath('data.comment_count', 0);

        foreach (range(1, 3) as $other) {
            Sanctum::actingAs(User::factory()->create());
            $this->postJson($url, ['reason' => 'hate'])->assertNoContent();
        }
        $this->assertNull($comment->fresh()?->hidden_at);

        Sanctum::actingAs(User::factory()->create());
        $this->postJson($url, ['reason' => 'harassment'])->assertNoContent();
        $this->assertNotNull($comment->fresh()?->hidden_at);

        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/v1/articles/{$comment->article_id}/comments")->assertJsonCount(0, 'data');
    }

    public function test_moderation_commands(): void
    {
        $article = Article::factory()->create();
        $comment = ArticleComment::factory()->for($article)->create();
        DB::table('article_comment_reports')->insert(['comment_id' => $comment->id, 'reporter_id' => User::factory()->create()->id, 'reason' => 'spam', 'created_at' => now(), 'updated_at' => now()]);

        $this->artisan('articles:feature', ['article' => $article->id])->assertSuccessful();
        $this->assertTrue($article->fresh()?->is_featured);
        $this->artisan('articles:feature', ['article' => $article->id, '--off' => true])->assertSuccessful();
        $this->assertFalse($article->fresh()?->is_featured);

        $this->artisan('articles:reports')->expectsOutputToContain('spam')->assertSuccessful();
        $this->artisan('articles:hide-comment', ['comment' => $comment->id])->assertSuccessful();
        $this->assertNotNull($comment->fresh()?->hidden_at);
        $this->artisan('articles:hide-comment', ['comment' => $comment->id, '--undo' => true])->assertSuccessful();
        $this->assertNull($comment->fresh()?->hidden_at);
    }
}
