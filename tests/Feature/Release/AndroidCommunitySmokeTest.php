<?php

declare(strict_types=1);

namespace Tests\Feature\Release;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class AndroidCommunitySmokeTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const POST_KEYS = ['id', 'author' => ['id', 'username', 'full_name', 'avatar_url'], 'status', 'visibility',
        'body', 'book', 'topics', 'images', 'like_count', 'comment_count', 'repost_count',
        'is_liked', 'is_saved', 'is_reposted', 'created_at', 'updated_at'];

    private const COMMENT_KEYS = ['id', 'post_id', 'parent_id', 'reply_to_author', 'author', 'body', 'is_deleted',
        'like_count', 'reply_count', 'replies', 'is_liked', 'created_at', 'updated_at'];

    public function test_android_community_screens_flow_end_to_end(): void
    {
        $author = User::factory()->create();
        $reader = User::factory()->create();

        Sanctum::actingAs($author);
        $postId = $this->postJson('/api/v1/community/posts', ['status' => 'published', 'body' => 'Đọc Truyện Kiều'])
            ->assertCreated()->assertJsonStructure(['data' => self::POST_KEYS])->json('data.id');

        Sanctum::actingAs($reader);
        $this->getJson('/api/v1/community/posts')
            ->assertOk()->assertJsonPath('data.0.id', $postId)
            ->assertJsonStructure(['data' => ['*' => self::POST_KEYS], 'meta' => ['current_page', 'per_page', 'total', 'last_page']]);
        $commentId = $this->postJson("/api/v1/community/posts/{$postId}/comments", ['body' => 'Hay quá'])
            ->assertCreated()->assertJsonStructure(['data' => self::COMMENT_KEYS])->json('data.id');

        Sanctum::actingAs($author);
        $this->postJson("/api/v1/community/posts/{$postId}/comments", ['body' => 'Cảm ơn', 'parent_id' => $commentId])
            ->assertCreated()->assertJsonPath('data.reply_to_author.id', $reader->id);

        Sanctum::actingAs($reader);
        $this->putJson("/api/v1/community/posts/{$postId}/like")->assertOk();
        $this->putJson("/api/v1/community/posts/{$postId}/save")->assertOk();
        $this->putJson("/api/v1/community/posts/{$postId}/repost")->assertOk();
        $this->putJson("/api/v1/community/comments/{$commentId}/like")->assertOk();

        $this->getJson("/api/v1/community/posts/{$postId}")
            ->assertOk()
            ->assertJsonPath('data.like_count', 1)
            ->assertJsonPath('data.comment_count', 2)
            ->assertJsonPath('data.repost_count', 1)
            ->assertJsonPath('data.is_liked', true)
            ->assertJsonPath('data.is_saved', true)
            ->assertJsonPath('data.is_reposted', true);
        $this->getJson("/api/v1/community/posts/{$postId}/comments")
            ->assertOk()
            ->assertJsonPath('data.0.is_liked', true)
            ->assertJsonPath('data.0.reply_count', 1)
            ->assertJsonPath('data.0.replies.0.author.id', $author->id);
        $this->getJson("/api/v1/community/comments/{$commentId}/replies")->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/community/me/saved-posts')->assertOk()->assertJsonPath('data.0.id', $postId);

        $this->deleteJson("/api/v1/community/posts/{$postId}/save")->assertOk()->assertJsonPath('data.is_saved', false);
        $this->getJson('/api/v1/community/me/saved-posts')->assertOk()->assertJsonPath('meta.total', 0);
    }
}
