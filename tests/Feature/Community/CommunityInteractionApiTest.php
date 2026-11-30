<?php

declare(strict_types=1);

namespace Tests\Feature\Community;

use App\Models\CommunityComment;
use App\Models\CommunityPost;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class CommunityInteractionApiTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_post_like_save_and_repost_are_idempotent(): void
    {
        $viewer = User::factory()->create();
        $post = CommunityPost::factory()->published()->create();
        Sanctum::actingAs($viewer);

        foreach (['like' => 'like_count', 'repost' => 'repost_count'] as $action => $count) {
            $flag = $action === 'like' ? 'is_liked' : 'is_reposted';
            $this->putJson("/api/v1/community/posts/{$post->id}/{$action}")->assertOk();
            $this->putJson("/api/v1/community/posts/{$post->id}/{$action}")
                ->assertOk()->assertJsonPath("data.{$count}", 1)->assertJsonPath("data.{$flag}", true);
            $this->deleteJson("/api/v1/community/posts/{$post->id}/{$action}")->assertOk();
            $this->deleteJson("/api/v1/community/posts/{$post->id}/{$action}")
                ->assertOk()->assertJsonPath("data.{$count}", 0)->assertJsonPath("data.{$flag}", false);
        }

        $this->putJson("/api/v1/community/posts/{$post->id}/save")->assertOk();
        $this->putJson("/api/v1/community/posts/{$post->id}/save")->assertOk()->assertJsonPath('data.is_saved', true);
        $this->assertDatabaseCount('community_post_saves', 1);
        $this->deleteJson("/api/v1/community/posts/{$post->id}/save")->assertOk()->assertJsonPath('data.is_saved', false);
    }

    public function test_private_posts_cannot_be_reposted_and_hidden_posts_return_not_found(): void
    {
        $author = User::factory()->create();
        $private = CommunityPost::factory()->for($author, 'author')->published()->private()->create();
        $draft = CommunityPost::factory()->for($author, 'author')->create();
        Sanctum::actingAs($author);

        $this->putJson("/api/v1/community/posts/{$private->id}/like")->assertOk()->assertJsonPath('data.is_liked', true);
        $this->putJson("/api/v1/community/posts/{$private->id}/repost")
            ->assertUnprocessable()->assertJsonStructure(['error' => ['fields' => ['post']]]);
        $this->putJson("/api/v1/community/posts/{$draft->id}/save")->assertNotFound();

        Sanctum::actingAs(User::factory()->create());
        $this->putJson("/api/v1/community/posts/{$private->id}/save")
            ->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');
        $this->assertDatabaseCount('community_post_reposts', 0);
        $this->assertDatabaseCount('community_post_saves', 0);
    }

    public function test_saved_posts_list_newest_saved_first_and_hides_posts_no_longer_visible(): void
    {
        $viewer = User::factory()->create();
        $first = CommunityPost::factory()->published()->create();
        $second = CommunityPost::factory()->published()->create();
        $hidden = CommunityPost::factory()->published()->create();
        CommunityPost::factory()->published()->create();
        DB::table('community_post_saves')->insert([
            ['post_id' => $first->id, 'user_id' => $viewer->id, 'created_at' => now()->subHour()],
            ['post_id' => $second->id, 'user_id' => $viewer->id, 'created_at' => now()],
            ['post_id' => $hidden->id, 'user_id' => $viewer->id, 'created_at' => now()],
        ]);
        DB::table('community_post_saves')->insert(['post_id' => $first->id, 'user_id' => User::factory()->create()->id]);
        $hidden->update(['visibility' => 'private']);
        Sanctum::actingAs($viewer);

        $this->getJson('/api/v1/community/me/saved-posts')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $second->id)
            ->assertJsonPath('data.0.is_saved', true)
            ->assertJsonPath('data.1.id', $first->id);
    }

    public function test_put_after_a_concurrent_insert_keeps_one_row(): void
    {
        $viewer = User::factory()->create();
        $post = CommunityPost::factory()->published()->create();
        $comment = CommunityComment::factory()->for($post, 'post')->create();
        // Simulates another request that inserted the same row first.
        DB::table('community_post_likes')->insert(['post_id' => $post->id, 'user_id' => $viewer->id]);
        DB::table('community_comment_likes')->insert(['comment_id' => $comment->id, 'user_id' => $viewer->id]);
        Sanctum::actingAs($viewer);

        $this->putJson("/api/v1/community/posts/{$post->id}/like")->assertOk()->assertJsonPath('data.like_count', 1);
        $this->putJson("/api/v1/community/comments/{$comment->id}/like")->assertOk()->assertJsonPath('data.like_count', 1);
        $this->assertDatabaseCount('community_post_likes', 1);
        $this->assertDatabaseCount('community_comment_likes', 1);
    }

    public function test_viewer_can_clear_own_interactions_after_post_becomes_hidden(): void
    {
        $viewer = User::factory()->create();
        $post = CommunityPost::factory()->published()->create();
        $comment = CommunityComment::factory()->for($post, 'post')->create();
        DB::table('community_post_saves')->insert(['post_id' => $post->id, 'user_id' => $viewer->id]);
        DB::table('community_comment_likes')->insert(['comment_id' => $comment->id, 'user_id' => $viewer->id]);
        $post->update(['visibility' => 'private']);
        Sanctum::actingAs($viewer);

        $this->deleteJson("/api/v1/community/posts/{$post->id}/save")->assertNotFound();
        $this->deleteJson("/api/v1/community/comments/{$comment->id}/like")->assertNotFound();
        $this->assertDatabaseCount('community_post_saves', 0);
        $this->assertDatabaseCount('community_comment_likes', 0);
    }

    public function test_comment_like_is_idempotent_and_tombstones_cannot_be_liked(): void
    {
        $comment = CommunityComment::factory()->create();
        $tombstone = CommunityComment::factory()->create(['body' => null, 'deleted_at' => now()]);
        Sanctum::actingAs(User::factory()->create());

        $this->putJson("/api/v1/community/comments/{$comment->id}/like")->assertOk();
        $this->putJson("/api/v1/community/comments/{$comment->id}/like")
            ->assertOk()->assertJsonPath('data.like_count', 1)->assertJsonPath('data.is_liked', true);
        $this->deleteJson("/api/v1/community/comments/{$comment->id}/like")
            ->assertOk()->assertJsonPath('data.like_count', 0)->assertJsonPath('data.is_liked', false);

        $this->putJson("/api/v1/community/comments/{$tombstone->id}/like")->assertNotFound();
        $this->assertDatabaseCount('community_comment_likes', 0);
    }
}
