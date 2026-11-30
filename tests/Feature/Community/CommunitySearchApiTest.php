<?php

declare(strict_types=1);

namespace Tests\Feature\Community;

use App\Models\CommunityPost;
use App\Models\CommunityTopic;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class CommunitySearchApiTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_search_matches_public_published_posts_accent_insensitively(): void
    {
        $viewer = User::factory()->create();
        $older = CommunityPost::factory()->published()->create(['body' => 'Đọc Truyện Kiều', 'published_at' => now()->subDay()]);
        $newer = CommunityPost::factory()->published()->create(['body' => 'truyen kieu hay qua']);
        CommunityPost::factory()->published()->private()->create(['body' => 'truyen kieu riêng']);
        CommunityPost::factory()->for($viewer, 'author')->create(['body' => 'truyen kieu nháp']);
        CommunityPost::factory()->published()->create(['body' => 'Lục Vân Tiên']);
        Sanctum::actingAs($viewer);

        $this->getJson('/api/v1/community/search?q=truyện kiều')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $newer->id)
            ->assertJsonPath('data.1.id', $older->id);
        $this->getJson('/api/v1/community/search?q=%25%25')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/community/search?q=a')
            ->assertUnprocessable()->assertJsonStructure(['error' => ['fields' => ['q']]]);
        $this->getJson('/api/v1/community/search')->assertUnprocessable();
    }

    public function test_topics_list_and_topic_feed_return_only_public_published_posts(): void
    {
        $poetry = CommunityTopic::factory()->create(['slug' => 'poetry', 'name' => 'Poetry']);
        $history = CommunityTopic::factory()->create(['slug' => 'history', 'name' => 'History']);
        $tagged = CommunityPost::factory()->published()->create();
        $tagged->topics()->attach($poetry);
        $private = CommunityPost::factory()->published()->private()->create();
        $private->topics()->attach($poetry);
        $draft = CommunityPost::factory()->create();
        $draft->topics()->attach($poetry);
        CommunityPost::factory()->published()->create()->topics()->attach($history);
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/community/topics')
            ->assertOk()
            ->assertExactJson(['data' => [
                ['slug' => 'history', 'name' => 'History'],
                ['slug' => 'poetry', 'name' => 'Poetry'],
            ]]);
        $this->getJson('/api/v1/community/topics/poetry/posts')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $tagged->id)
            ->assertJsonPath('data.0.topics.0.slug', 'poetry');
        $this->getJson('/api/v1/community/topics/missing/posts')
            ->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');
    }
}
