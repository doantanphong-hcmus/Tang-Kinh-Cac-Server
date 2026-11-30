<?php

declare(strict_types=1);

namespace Tests\Feature\Community;

use App\Models\CommunityComment;
use App\Models\CommunityNotification;
use App\Models\CommunityPost;
use App\Models\CommunityPostImage;
use App\Models\CommunityTopic;
use App\Models\User;
use Database\Seeders\CommunityTopicSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

final class CommunityVisibilityTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_public_scope_excludes_private_posts_and_drafts(): void
    {
        $author = User::factory()->create();
        $public = CommunityPost::factory()->for($author, 'author')->published()->create();
        CommunityPost::factory()->for($author, 'author')->published()->private()->create();
        CommunityPost::factory()->for($author, 'author')->create();

        $this->assertSame([$public->id], CommunityPost::query()->publiclyVisible()->pluck('id')->all());
    }

    public function test_viewer_sees_own_private_posts_and_drafts_but_not_another_users(): void
    {
        $author = User::factory()->create();
        $viewer = User::factory()->create();
        $public = CommunityPost::factory()->for($author, 'author')->published()->create();
        CommunityPost::factory()->for($author, 'author')->published()->private()->create();
        CommunityPost::factory()->for($author, 'author')->create();
        $ownPrivate = CommunityPost::factory()->for($viewer, 'author')->published()->private()->create();
        $ownDraft = CommunityPost::factory()->for($viewer, 'author')->create();

        $this->assertEqualsCanonicalizing(
            [$public->id, $ownPrivate->id, $ownDraft->id],
            CommunityPost::query()->visibleTo($viewer)->pluck('id')->all(),
        );
    }

    public function test_factories_support_nested_replies_and_ordered_images(): void
    {
        $post = CommunityPost::factory()->published()->create();
        $root = CommunityComment::factory()->for($post, 'post')->create();
        $reply = CommunityComment::factory()->replyTo($root)->create();
        $nested = CommunityComment::factory()->replyTo($reply)->create();
        CommunityPostImage::factory()->attachedTo($post, 1)->create();
        CommunityPostImage::factory()->attachedTo($post, 0)->create();

        $this->assertSame($reply->id, $nested->parent->id);
        $this->assertSame($post->id, $nested->post->id);
        $this->assertSame([0, 1], $post->images->pluck('sort_order')->all());
    }

    public function test_comments_and_images_follow_post_visibility(): void
    {
        $author = User::factory()->create();
        $viewer = User::factory()->create();
        $publicPost = CommunityPost::factory()->for($author, 'author')->published()->create();
        $privatePost = CommunityPost::factory()->for($author, 'author')->published()->private()->create();
        $publicComment = CommunityComment::factory()->for($publicPost, 'post')->create();
        CommunityComment::factory()->for($privatePost, 'post')->create();
        $publicImage = CommunityPostImage::factory()->attachedTo($publicPost)->create();
        CommunityPostImage::factory()->attachedTo($privatePost)->create();
        CommunityPostImage::factory()->for($author, 'owner')->create();

        $this->assertSame([$publicComment->id], CommunityComment::query()->visibleTo($viewer)->pluck('id')->all());
        $this->assertSame([$publicImage->id], CommunityPostImage::query()->visibleTo($viewer)->pluck('id')->all());
        $this->assertSame(2, CommunityComment::query()->visibleTo($author)->count());
        $this->assertSame(3, CommunityPostImage::query()->visibleTo($author)->count());
    }

    public function test_notification_scope_returns_only_recipient_records(): void
    {
        $viewer = User::factory()->create();
        $own = CommunityNotification::factory()->for($viewer, 'recipient')->create();
        CommunityNotification::factory()->create();

        $this->assertSame([$own->id], CommunityNotification::query()->visibleTo($viewer)->pluck('id')->all());
    }

    public function test_topic_seeder_is_repeatable_and_notifications_can_be_created(): void
    {
        $this->seed(CommunityTopicSeeder::class);
        $this->seed(CommunityTopicSeeder::class);
        $notification = CommunityNotification::factory()->create();

        $this->assertSame(3, CommunityTopic::query()->count());
        $this->assertSame('follow', $notification->type);
        $this->assertNotSame($notification->recipient_id, $notification->actor_id);
    }
}
