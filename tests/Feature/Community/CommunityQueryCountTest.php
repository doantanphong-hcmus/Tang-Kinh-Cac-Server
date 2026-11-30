<?php

declare(strict_types=1);

namespace Tests\Feature\Community;

use App\Models\CommunityComment;
use App\Models\CommunityNotification;
use App\Models\CommunityPost;
use App\Models\CommunityPostImage;
use App\Models\CommunityTopic;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Fixed query counts per page: a lazy-loaded relation in a resource would make these grow with page size.
 */
final class CommunityQueryCountTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_public_feed_query_count_does_not_grow_with_page_size(): void
    {
        $viewer = User::factory()->create();
        $topic = CommunityTopic::factory()->create();
        CommunityPost::factory()->published()->count(20)->create()->each(function (CommunityPost $post) use ($topic, $viewer): void {
            $post->topics()->attach($topic);
            $post->likes()->attach($viewer);
            CommunityPostImage::factory()->attachedTo($post)->create();
            CommunityComment::factory()->for($post, 'post')->create();
        });
        Sanctum::actingAs($viewer);
        $this->expectsDatabaseQueryCount(5);

        $this->getJson('/api/v1/community/posts?per_page=20')->assertOk()->assertJsonCount(20, 'data');
    }

    public function test_comment_thread_query_count_does_not_grow_with_page_size(): void
    {
        $post = CommunityPost::factory()->published()->create();
        CommunityComment::factory()->for($post, 'post')->count(20)->create()->each(
            fn (CommunityComment $comment) => CommunityComment::factory()->replyTo($comment)->count(2)->create(),
        );
        Sanctum::actingAs(User::factory()->create());
        $this->expectsDatabaseQueryCount(9);

        $this->getJson("/api/v1/community/posts/{$post->id}/comments?per_page=20")->assertOk()->assertJsonCount(20, 'data');
    }

    public function test_notification_list_query_count_does_not_grow_with_page_size(): void
    {
        $recipient = User::factory()->create();
        $post = CommunityPost::factory()->for($recipient, 'author')->published()->create();
        foreach (range(1, 10) as $index) {
            $comment = CommunityComment::factory()->for($post, 'post')->create();
            CommunityNotification::factory()->for($recipient, 'recipient')->create([
                'actor_id' => $comment->author_id,
                'type' => 'comment',
                'post_id' => $post->id,
                'comment_id' => $comment->id,
            ]);
            CommunityNotification::factory()->for($recipient, 'recipient')->create();
        }
        Sanctum::actingAs($recipient);
        $this->expectsDatabaseQueryCount(5);

        $this->getJson('/api/v1/community/notifications?per_page=20')->assertOk()->assertJsonCount(20, 'data');
    }
}
