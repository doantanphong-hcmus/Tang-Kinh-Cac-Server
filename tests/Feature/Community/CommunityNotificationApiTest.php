<?php

declare(strict_types=1);

namespace Tests\Feature\Community;

use App\Models\CommunityNotification;
use App\Models\CommunityPost;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class CommunityNotificationApiTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_interactions_notify_the_target_once_and_never_the_actor(): void
    {
        $author = User::factory()->create();
        $reader = User::factory()->create();
        $post = CommunityPost::factory()->for($author, 'author')->published()->create();

        Sanctum::actingAs($reader);
        $commentId = $this->postJson("/api/v1/community/posts/{$post->id}/comments", ['body' => 'Hay quá'])
            ->assertCreated()->json('data.id');
        $this->putJson("/api/v1/community/posts/{$post->id}/like")->assertOk();
        $this->putJson("/api/v1/community/posts/{$post->id}/like")->assertOk();
        $this->putJson("/api/v1/community/posts/{$post->id}/save")->assertOk();
        $this->putJson("/api/v1/community/posts/{$post->id}/repost")->assertOk();
        $this->putJson("/api/v1/community/users/{$author->id}/follow")->assertOk();
        $this->putJson("/api/v1/community/users/{$author->id}/follow")->assertOk();

        Sanctum::actingAs($author);
        $replyId = $this->postJson("/api/v1/community/posts/{$post->id}/comments", ['body' => 'Cảm ơn', 'parent_id' => $commentId])
            ->assertCreated()->json('data.id');
        $this->postJson("/api/v1/community/posts/{$post->id}/comments", ['body' => 'Tự bình luận'])->assertCreated();
        $this->putJson("/api/v1/community/posts/{$post->id}/like")->assertOk();

        Sanctum::actingAs($reader);
        $this->putJson("/api/v1/community/comments/{$replyId}/like")->assertOk();

        $this->assertSame(
            ['comment', 'comment_like', 'follow', 'post_like', 'repost'],
            CommunityNotification::query()->where('recipient_id', $author->id)->orderBy('type')->pluck('type')->all(),
        );
        $this->getJson('/api/v1/community/notifications')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.type', 'reply')
            ->assertJsonPath('data.0.actor.id', $author->id)
            ->assertJsonPath('data.0.actor.avatar_url', null)
            ->assertJsonPath('data.0.post_id', $post->id)
            ->assertJsonPath('data.0.comment_id', $replyId)
            ->assertJsonPath('data.0.is_available', true)
            ->assertJsonPath('data.0.read_at', null);
    }

    public function test_only_the_recipient_can_mark_notifications_read(): void
    {
        $recipient = User::factory()->create();
        $notification = CommunityNotification::factory()->for($recipient, 'recipient')->create();
        CommunityNotification::factory()->for($recipient, 'recipient')->create();
        CommunityNotification::factory()->create();

        Sanctum::actingAs(User::factory()->create());
        $this->patchJson("/api/v1/community/notifications/{$notification->id}/read")
            ->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');
        $this->getJson('/api/v1/community/notifications')->assertOk()->assertJsonPath('meta.total', 0);

        Sanctum::actingAs($recipient);
        $readAt = $this->patchJson("/api/v1/community/notifications/{$notification->id}/read")
            ->assertOk()->assertJsonPath('data.id', $notification->id)->json('data.read_at');
        $this->assertNotNull($readAt);
        $this->postJson('/api/v1/community/notifications/read-all')
            ->assertOk()->assertExactJson(['data' => ['updated_count' => 1]]);
        $this->assertSame(1, CommunityNotification::query()->whereNull('read_at')->count());
    }

    public function test_notification_is_unavailable_once_its_target_is_hidden(): void
    {
        $author = User::factory()->create();
        $reader = User::factory()->create();
        $post = CommunityPost::factory()->for($author, 'author')->published()->create();
        CommunityNotification::factory()->for($reader, 'recipient')->for($author, 'actor')
            ->create(['type' => 'repost', 'post_id' => $post->id]);
        $post->update(['visibility' => 'private']);

        Sanctum::actingAs($reader);
        $this->getJson('/api/v1/community/notifications')
            ->assertOk()
            ->assertJsonPath('data.0.is_available', false)
            ->assertJsonPath('data.0.post_id', null)
            ->assertJsonPath('data.0.comment_id', null);
    }
}
