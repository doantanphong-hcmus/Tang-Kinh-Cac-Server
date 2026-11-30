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

final class CommunityCommentApiTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_root_comments_page_newest_first_with_three_oldest_reply_previews(): void
    {
        $viewer = User::factory()->create();
        $post = CommunityPost::factory()->published()->create();
        $older = CommunityComment::factory()->for($post, 'post')->create(['created_at' => now()->subHour()]);
        $newer = CommunityComment::factory()->for($post, 'post')->create();
        $replies = collect(range(4, 1))->map(fn (int $minutes): CommunityComment => CommunityComment::factory()
            ->replyTo($older)->create(['created_at' => now()->subMinutes($minutes)]));
        CommunityComment::factory()->replyTo($replies[0])->create();
        DB::table('community_comment_likes')->insert(['comment_id' => $older->id, 'user_id' => $viewer->id]);
        Sanctum::actingAs($viewer);

        $this->getJson("/api/v1/community/posts/{$post->id}/comments")
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $newer->id)
            ->assertJsonPath('data.0.replies', [])
            ->assertJsonPath('data.1.id', $older->id)
            ->assertJsonPath('data.1.reply_count', 4)
            ->assertJsonPath('data.1.like_count', 1)
            ->assertJsonPath('data.1.is_liked', true)
            ->assertJsonCount(3, 'data.1.replies')
            ->assertJsonPath('data.1.replies.0.id', $replies[0]->id)
            ->assertJsonPath('data.1.replies.0.reply_count', 1)
            ->assertJsonPath('data.1.replies.0.reply_to_author.id', $older->author_id);

        $this->getJson("/api/v1/community/posts/{$post->id}")->assertJsonPath('data.comment_count', 7);
    }

    public function test_replies_page_lists_direct_replies_oldest_first(): void
    {
        $post = CommunityPost::factory()->published()->create();
        $root = CommunityComment::factory()->for($post, 'post')->create();
        $first = CommunityComment::factory()->replyTo($root)->create(['created_at' => now()->subMinute()]);
        $second = CommunityComment::factory()->replyTo($root)->create();
        $nested = CommunityComment::factory()->replyTo($first)->create();
        Sanctum::actingAs(User::factory()->create());

        $this->getJson("/api/v1/community/comments/{$root->id}/replies?per_page=1")
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $first->id)
            ->assertJsonPath('data.0.replies.0.id', $nested->id);
        $this->getJson("/api/v1/community/comments/{$root->id}/replies?page=2&per_page=1")
            ->assertJsonPath('data.0.id', $second->id);
    }

    public function test_user_can_comment_and_reply_to_any_live_comment_in_same_post(): void
    {
        $user = User::factory()->create();
        $post = CommunityPost::factory()->published()->create();
        $otherPostComment = CommunityComment::factory()->create();
        Sanctum::actingAs($user);

        $rootId = $this->postJson("/api/v1/community/posts/{$post->id}/comments", ['body' => '  First  '])
            ->assertCreated()
            ->assertJsonPath('data.body', 'First')
            ->assertJsonPath('data.parent_id', null)
            ->assertJsonPath('data.author.id', $user->id)
            ->json('data.id');
        $this->postJson("/api/v1/community/posts/{$post->id}/comments", ['body' => 'Reply', 'parent_id' => $rootId])
            ->assertCreated()
            ->assertJsonPath('data.parent_id', $rootId)
            ->assertJsonPath('data.reply_to_author.id', $user->id);

        $this->postJson("/api/v1/community/posts/{$post->id}/comments", ['body' => 'x', 'parent_id' => $otherPostComment->id])
            ->assertUnprocessable()->assertJsonStructure(['error' => ['fields' => ['parent_id']]]);
        $this->postJson("/api/v1/community/posts/{$post->id}/comments", ['body' => '   '])
            ->assertUnprocessable()->assertJsonStructure(['error' => ['fields' => ['body']]]);
        $this->postJson("/api/v1/community/posts/{$post->id}/comments", ['body' => str_repeat('á', 2001)])
            ->assertUnprocessable()->assertJsonStructure(['error' => ['fields' => ['body']]]);
        $this->assertDatabaseCount('community_comments', 3);
    }

    public function test_comments_of_invisible_posts_return_not_found(): void
    {
        $private = CommunityPost::factory()->published()->private()->create();
        $comment = CommunityComment::factory()->for($private, 'post')->create();
        Sanctum::actingAs(User::factory()->create());

        $this->getJson("/api/v1/community/posts/{$private->id}/comments")
            ->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');
        $this->postJson("/api/v1/community/posts/{$private->id}/comments", ['body' => ''])->assertNotFound();
        $this->getJson("/api/v1/community/comments/{$comment->id}/replies")->assertNotFound();
        $this->patchJson("/api/v1/community/comments/{$comment->id}", ['body' => 'x'])->assertNotFound();
        $this->deleteJson("/api/v1/community/comments/{$comment->id}")->assertNotFound();
    }

    public function test_only_author_can_edit_and_parent_cannot_change(): void
    {
        $author = User::factory()->create();
        $comment = CommunityComment::factory()->for($author, 'author')->create();
        $other = CommunityComment::factory()->create(['post_id' => $comment->post_id]);
        Sanctum::actingAs(User::factory()->create());

        $this->patchJson("/api/v1/community/comments/{$comment->id}", ['body' => 'Hijack'])
            ->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');
        $this->deleteJson("/api/v1/community/comments/{$comment->id}")->assertForbidden();

        Sanctum::actingAs($author);
        $this->patchJson("/api/v1/community/comments/{$comment->id}", ['body' => 'Edited', 'parent_id' => $other->id])
            ->assertOk()
            ->assertJsonPath('data.body', 'Edited')
            ->assertJsonPath('data.parent_id', null);
    }

    public function test_deleting_comment_with_replies_leaves_tombstone(): void
    {
        $author = User::factory()->create();
        $post = CommunityPost::factory()->published()->create();
        $root = CommunityComment::factory()->for($post, 'post')->for($author, 'author')->create();
        $reply = CommunityComment::factory()->replyTo($root)->for($author, 'author')->create();
        Sanctum::actingAs($author);

        $this->deleteJson("/api/v1/community/comments/{$root->id}")->assertNoContent();
        $this->assertDatabaseHas('community_comments', ['id' => $root->id, 'body' => null]);
        $this->getJson("/api/v1/community/posts/{$post->id}/comments")
            ->assertJsonPath('data.0.is_deleted', true)
            ->assertJsonPath('data.0.body', null)
            ->assertJsonPath('data.0.author', null)
            ->assertJsonPath('data.0.reply_count', 1)
            ->assertJsonPath('data.0.replies.0.reply_to_author', null);
        $this->getJson("/api/v1/community/posts/{$post->id}")->assertJsonPath('data.comment_count', 1);

        $this->patchJson("/api/v1/community/comments/{$root->id}", ['body' => 'Back'])->assertNotFound();
        $this->postJson("/api/v1/community/posts/{$post->id}/comments", ['body' => 'x', 'parent_id' => $root->id])
            ->assertUnprocessable();

        $this->deleteJson("/api/v1/community/comments/{$reply->id}")->assertNoContent();
        $this->assertDatabaseMissing('community_comments', ['id' => $reply->id]);
    }
}
