<?php

declare(strict_types=1);

namespace Tests\Feature\Community;

use App\Models\Book;
use App\Models\CommunityPost;
use App\Models\CommunityPostImage;
use App\Models\CommunityTopic;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class CommunityPostApiTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_posts_require_authentication(): void
    {
        $this->getJson('/api/v1/community/posts')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }

    public function test_author_can_create_draft_then_publish_with_book_and_topic(): void
    {
        $author = User::factory()->create();
        $book = Book::factory()->published()->create();
        $topic = CommunityTopic::factory()->create();
        Sanctum::actingAs($author);

        $draft = $this->postJson('/api/v1/community/posts', [
            'status' => 'draft',
            'body' => '',
            'book_id' => $book->id,
            'topic_slugs' => [$topic->slug],
        ])->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.body', null)
            ->assertJsonPath('data.book.id', $book->id)
            ->assertJsonPath('data.topics.0.slug', $topic->slug)
            ->assertJsonPath('data.images', []);
        $postId = $draft->json('data.id');

        $this->patchJson("/api/v1/community/posts/{$postId}", [
            'status' => 'published',
            'visibility' => 'private',
            'body' => '  A new post  ',
        ])->assertOk()
            ->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.visibility', 'private')
            ->assertJsonPath('data.body', 'A new post')
            ->assertJsonPath('data.like_count', 0)
            ->assertJsonPath('data.is_liked', false);

        $this->assertDatabaseHas('community_posts', [
            'id' => $postId,
            'author_id' => $author->id,
            'status' => 'published',
            'visibility' => 'private',
        ]);
        $this->assertDatabaseHas('community_post_topic', ['post_id' => $postId, 'topic_id' => $topic->id]);
    }

    public function test_public_feed_and_author_feed_exclude_private_posts_and_drafts(): void
    {
        $author = User::factory()->create();
        $viewer = User::factory()->create();
        $older = CommunityPost::factory()->for($author, 'author')->published()->create(['published_at' => now()->subDay()]);
        $newer = CommunityPost::factory()->for($author, 'author')->published()->create();
        CommunityPost::factory()->for($author, 'author')->published()->private()->create();
        CommunityPost::factory()->for($author, 'author')->create();
        Sanctum::actingAs($viewer);

        $this->getJson('/api/v1/community/posts?per_page=1')
            ->assertOk()
            ->assertJsonPath('data.0.id', $newer->id)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.per_page', 1);

        $this->getJson("/api/v1/community/users/{$author->id}/posts")
            ->assertOk()
            ->assertJsonPath('data.0.id', $newer->id)
            ->assertJsonPath('data.1.id', $older->id)
            ->assertJsonPath('meta.total', 2);
    }

    public function test_author_can_replace_topics_and_remove_book_without_changing_author(): void
    {
        $author = User::factory()->create();
        $otherUser = User::factory()->create();
        $book = Book::factory()->published()->create();
        $firstTopic = CommunityTopic::factory()->create();
        $secondTopic = CommunityTopic::factory()->create();
        $post = CommunityPost::factory()->for($author, 'author')->published()->create(['book_id' => $book->id]);
        $post->topics()->attach($firstTopic);
        Sanctum::actingAs($author);

        $this->patchJson("/api/v1/community/posts/{$post->id}", [
            'body' => 'Edited text',
            'book_id' => null,
            'topic_slugs' => [$secondTopic->slug],
            'author_id' => $otherUser->id,
        ])->assertOk()
            ->assertJsonPath('data.body', 'Edited text')
            ->assertJsonPath('data.book', null)
            ->assertJsonPath('data.topics.0.slug', $secondTopic->slug)
            ->assertJsonPath('data.author.id', $author->id);

        $this->assertDatabaseHas('community_posts', ['id' => $post->id, 'author_id' => $author->id, 'book_id' => null]);
        $this->assertDatabaseMissing('community_post_topic', ['post_id' => $post->id, 'topic_id' => $firstTopic->id]);
        $this->assertDatabaseHas('community_post_topic', ['post_id' => $post->id, 'topic_id' => $secondTopic->id]);
    }

    public function test_own_lists_separate_published_posts_and_drafts(): void
    {
        $author = User::factory()->create();
        $public = CommunityPost::factory()->for($author, 'author')->published()->create();
        $private = CommunityPost::factory()->for($author, 'author')->published()->private()->create();
        $draft = CommunityPost::factory()->for($author, 'author')->create();
        Sanctum::actingAs($author);

        $this->getJson('/api/v1/community/me/posts')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonFragment(['id' => $public->id])
            ->assertJsonFragment(['id' => $private->id]);
        $this->getJson('/api/v1/community/me/drafts')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $draft->id);
    }

    public function test_post_response_calculates_counts_and_viewer_flags_from_database(): void
    {
        $author = User::factory()->create();
        $viewer = User::factory()->create();
        $post = CommunityPost::factory()->for($author, 'author')->published()->create();
        DB::table('community_post_likes')->insert(['post_id' => $post->id, 'user_id' => $viewer->id]);
        DB::table('community_post_saves')->insert(['post_id' => $post->id, 'user_id' => $viewer->id]);
        DB::table('community_post_reposts')->insert(['post_id' => $post->id, 'user_id' => $viewer->id]);
        DB::table('community_comments')->insert([
            'post_id' => $post->id,
            'author_id' => $viewer->id,
            'body' => 'A reply',
        ]);
        Sanctum::actingAs($viewer);

        $this->getJson("/api/v1/community/posts/{$post->id}")
            ->assertOk()
            ->assertJsonPath('data.like_count', 1)
            ->assertJsonPath('data.comment_count', 1)
            ->assertJsonPath('data.repost_count', 1)
            ->assertJsonPath('data.is_liked', true)
            ->assertJsonPath('data.is_saved', true)
            ->assertJsonPath('data.is_reposted', true);
    }

    public function test_private_detail_is_hidden_from_other_users(): void
    {
        $author = User::factory()->create();
        $viewer = User::factory()->create();
        $post = CommunityPost::factory()->for($author, 'author')->published()->private()->create();
        Sanctum::actingAs($viewer);

        $this->getJson("/api/v1/community/posts/{$post->id}")
            ->assertNotFound()
            ->assertJsonPath('error.code', 'NOT_FOUND');
    }

    public function test_only_author_can_edit_or_delete_post(): void
    {
        $author = User::factory()->create();
        $viewer = User::factory()->create();
        $post = CommunityPost::factory()->for($author, 'author')->published()->create();
        Sanctum::actingAs($viewer);

        $this->patchJson("/api/v1/community/posts/{$post->id}", ['body' => 'Unauthorized'])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'FORBIDDEN');
        $this->deleteJson("/api/v1/community/posts/{$post->id}")
            ->assertForbidden();
        $this->assertDatabaseHas('community_posts', ['id' => $post->id, 'body' => $post->body]);

        Sanctum::actingAs($author);
        $this->deleteJson("/api/v1/community/posts/{$post->id}")->assertNoContent();
        $this->assertDatabaseMissing('community_posts', ['id' => $post->id]);
    }

    public function test_published_post_needs_body_or_owned_image(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/community/posts', [
            'status' => 'published',
            'body' => '   ',
        ])->assertUnprocessable()
            ->assertJsonStructure(['error' => ['fields' => ['body']]]);

        $this->postJson('/api/v1/community/posts', [
            'status' => 'published',
            'image_ids' => [9],
        ])->assertUnprocessable()
            ->assertJsonStructure(['error' => ['fields' => ['image_ids']]]);
        $this->assertDatabaseCount('community_posts', 0);
    }

    public function test_post_cannot_return_to_draft_or_clear_its_only_content(): void
    {
        $author = User::factory()->create();
        $post = CommunityPost::factory()->for($author, 'author')->published()->create();
        Sanctum::actingAs($author);

        $this->patchJson("/api/v1/community/posts/{$post->id}", ['status' => 'draft'])
            ->assertUnprocessable()->assertJsonStructure(['error' => ['fields' => ['status']]]);
        $this->patchJson("/api/v1/community/posts/{$post->id}", ['body' => null])
            ->assertUnprocessable()->assertJsonStructure(['error' => ['fields' => ['body']]]);
        $this->assertDatabaseHas('community_posts', ['id' => $post->id, 'status' => 'published']);
    }

    public function test_unpublished_book_cannot_be_attached(): void
    {
        $book = Book::factory()->create();
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/community/posts', ['book_id' => $book->id])
            ->assertNotFound()
            ->assertJsonPath('error.code', 'BOOK_NOT_FOUND');
        $this->assertDatabaseCount('community_posts', 0);
    }

    public function test_list_rejects_unbounded_page_size(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/community/posts?per_page=51')
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['fields' => ['per_page']]]);
    }

    public function test_post_with_images_preserves_submitted_order(): void
    {
        Storage::fake('community');
        $author = User::factory()->create();
        $img1 = CommunityPostImage::factory()->for($author, 'owner')->create(['storage_path' => 'img1.jpg']);
        $img2 = CommunityPostImage::factory()->for($author, 'owner')->create(['storage_path' => 'img2.jpg']);
        Sanctum::actingAs($author);

        $this->postJson('/api/v1/community/posts', [
            'status' => 'published',
            'body' => 'Post with images',
            'image_ids' => [$img2->id, $img1->id],
        ])->assertCreated()
            ->assertJsonPath('data.images.0.id', $img2->id)
            ->assertJsonPath('data.images.1.id', $img1->id);
    }

    public function test_deleting_post_removes_attached_images_from_storage(): void
    {
        Storage::fake('community');
        $author = User::factory()->create();
        Storage::disk('community')->put('images/attached.jpg', 'bytes');
        $post = CommunityPost::factory()->for($author, 'author')->published()->create();
        CommunityPostImage::factory()->attachedTo($post)->create(['storage_path' => 'images/attached.jpg']);
        Sanctum::actingAs($author);

        $this->deleteJson("/api/v1/community/posts/{$post->id}")->assertNoContent();
        Storage::disk('community')->assertMissing('images/attached.jpg');
    }
}
