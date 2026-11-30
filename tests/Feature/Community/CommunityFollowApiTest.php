<?php

declare(strict_types=1);

namespace Tests\Feature\Community;

use App\Models\CommunityPost;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class CommunityFollowApiTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_follow_is_idempotent_and_profile_reports_counts_and_state(): void
    {
        $viewer = User::factory()->create();
        $author = User::factory()->create();
        $other = User::factory()->create();
        DB::table('community_follows')->insert([
            ['follower_id' => $other->id, 'followed_id' => $author->id],
            ['follower_id' => $author->id, 'followed_id' => $other->id],
        ]);
        Sanctum::actingAs($viewer);

        $this->getJson("/api/v1/community/users/{$author->id}")
            ->assertOk()
            ->assertJsonPath('data.username', $author->username)
            ->assertJsonPath('data.avatar_url', null)
            ->assertJsonPath('data.follower_count', 1)
            ->assertJsonPath('data.following_count', 1)
            ->assertJsonPath('data.is_following', false);
        $this->putJson("/api/v1/community/users/{$author->id}/follow")->assertOk();
        $this->putJson("/api/v1/community/users/{$author->id}/follow")
            ->assertOk()->assertJsonPath('data.follower_count', 2)->assertJsonPath('data.is_following', true);
        $this->deleteJson("/api/v1/community/users/{$author->id}/follow")->assertOk();
        $this->deleteJson("/api/v1/community/users/{$author->id}/follow")
            ->assertOk()->assertJsonPath('data.follower_count', 1)->assertJsonPath('data.is_following', false);

        $this->putJson("/api/v1/community/users/{$viewer->id}/follow")
            ->assertUnprocessable()->assertJsonStructure(['error' => ['fields' => ['user']]]);
        $this->getJson('/api/v1/community/users/999999')->assertNotFound();
    }

    public function test_following_feed_shows_only_public_posts_of_followed_authors(): void
    {
        $viewer = User::factory()->create();
        $followed = User::factory()->create();
        $older = CommunityPost::factory()->for($followed, 'author')->published()->create(['published_at' => now()->subDay()]);
        $newer = CommunityPost::factory()->for($followed, 'author')->published()->create();
        CommunityPost::factory()->for($followed, 'author')->published()->private()->create();
        CommunityPost::factory()->for($followed, 'author')->create();
        $stranger = CommunityPost::factory()->published()->create();
        DB::table('community_follows')->insert(['follower_id' => $viewer->id, 'followed_id' => $followed->id]);
        Sanctum::actingAs($viewer);

        $this->getJson('/api/v1/community/following-feed')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $newer->id)
            ->assertJsonPath('data.1.id', $older->id);
        $this->getJson('/api/v1/community/discover')
            ->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('data.0.id', $stranger->id)
            ->assertJsonPath('data.1.id', $newer->id);
    }
}
