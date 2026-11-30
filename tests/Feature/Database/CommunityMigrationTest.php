<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class CommunityMigrationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_nested_replies_and_ordered_images_can_be_stored(): void
    {
        $author = User::factory()->create();
        $postId = $this->createPost($author);
        $rootId = $this->createComment($postId, $author);
        $replyId = $this->createComment($postId, $author, $rootId);
        $nestedReplyId = $this->createComment($postId, $author, $replyId);

        DB::table('community_post_images')->insert([
            $this->imageAttributes($author, $postId, 'first.jpg', 0),
            $this->imageAttributes($author, $postId, 'second.jpg', 1),
        ]);

        $this->assertDatabaseHas('community_comments', [
            'id' => $nestedReplyId,
            'parent_id' => $replyId,
            'post_id' => $postId,
        ]);
        $this->assertSame(
            ['first.jpg', 'second.jpg'],
            DB::table('community_post_images')->where('post_id', $postId)->orderBy('sort_order')->pluck('storage_path')->all(),
        );
    }

    public function test_reply_cannot_reference_comment_on_another_post(): void
    {
        $author = User::factory()->create();
        $firstPostId = $this->createPost($author);
        $secondPostId = $this->createPost($author);
        $parentId = $this->createComment($firstPostId, $author);

        $this->expectException(QueryException::class);

        $this->createComment($secondPostId, $author, $parentId);
    }

    public function test_image_cannot_be_attached_to_another_users_post(): void
    {
        $author = User::factory()->create();
        $otherUser = User::factory()->create();
        $postId = $this->createPost($author);

        $this->expectException(QueryException::class);

        DB::table('community_post_images')->insert($this->imageAttributes($otherUser, $postId, 'foreign.jpg', 0));
    }

    public function test_duplicate_image_position_is_rejected(): void
    {
        $author = User::factory()->create();
        $postId = $this->createPost($author);
        DB::table('community_post_images')->insert($this->imageAttributes($author, $postId, 'first.jpg', 0));

        $this->expectException(QueryException::class);

        DB::table('community_post_images')->insert($this->imageAttributes($author, $postId, 'second.jpg', 0));
    }

    public function test_post_body_cannot_exceed_contract_limit(): void
    {
        $author = User::factory()->create();

        $this->expectException(QueryException::class);

        DB::table('community_posts')->insert([
            'author_id' => $author->id,
            'body' => str_repeat('x', 5001),
        ]);
    }

    public function test_comment_body_cannot_exceed_contract_limit(): void
    {
        $author = User::factory()->create();
        $postId = $this->createPost($author);

        $this->expectException(QueryException::class);

        DB::table('community_comments')->insert([
            'post_id' => $postId,
            'author_id' => $author->id,
            'body' => str_repeat('x', 2001),
        ]);
    }

    #[DataProvider('uniqueInteractionTables')]
    public function test_duplicate_interaction_is_rejected(string $table, string $targetColumn): void
    {
        $author = User::factory()->create();
        $actor = User::factory()->create();
        $postId = $this->createPost($author);
        $targetId = $targetColumn === 'comment_id' ? $this->createComment($postId, $author) : $postId;
        $values = [$targetColumn => $targetId, 'user_id' => $actor->id];
        DB::table($table)->insert($values);

        $this->expectException(QueryException::class);

        DB::table($table)->insert($values);
    }

    public function test_user_cannot_follow_themselves(): void
    {
        $user = User::factory()->create();

        $this->expectException(QueryException::class);

        DB::table('community_follows')->insert(['follower_id' => $user->id, 'followed_id' => $user->id]);
    }

    public function test_user_cannot_follow_the_same_account_twice(): void
    {
        $follower = User::factory()->create();
        $followed = User::factory()->create();
        $values = ['follower_id' => $follower->id, 'followed_id' => $followed->id];
        DB::table('community_follows')->insert($values);

        $this->expectException(QueryException::class);

        DB::table('community_follows')->insert($values);
    }

    public function test_deleted_comment_keeps_its_replies_and_has_no_body(): void
    {
        $author = User::factory()->create();
        $postId = $this->createPost($author);
        $rootId = $this->createComment($postId, $author);
        $replyId = $this->createComment($postId, $author, $rootId);

        DB::table('community_comments')->where('id', $rootId)->update([
            'body' => null,
            'deleted_at' => now(),
        ]);

        $this->assertDatabaseHas('community_comments', ['id' => $rootId, 'body' => null]);
        $this->assertDatabaseHas('community_comments', ['id' => $replyId, 'parent_id' => $rootId]);
    }

    public function test_deleting_post_removes_interactions_and_preserves_notification_without_target(): void
    {
        $author = User::factory()->create();
        $actor = User::factory()->create();
        $postId = $this->createPost($author);
        $commentId = $this->createComment($postId, $actor);
        DB::table('community_post_likes')->insert(['post_id' => $postId, 'user_id' => $actor->id]);
        DB::table('community_notifications')->insert([
            'recipient_id' => $author->id,
            'actor_id' => $actor->id,
            'type' => 'comment',
            'post_id' => $postId,
            'comment_id' => $commentId,
        ]);

        DB::table('community_posts')->where('id', $postId)->delete();

        $this->assertDatabaseCount('community_comments', 0);
        $this->assertDatabaseCount('community_post_likes', 0);
        $this->assertDatabaseHas('community_notifications', [
            'recipient_id' => $author->id,
            'post_id' => null,
            'comment_id' => null,
        ]);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function uniqueInteractionTables(): array
    {
        return [
            'post like' => ['community_post_likes', 'post_id'],
            'comment like' => ['community_comment_likes', 'comment_id'],
            'post save' => ['community_post_saves', 'post_id'],
            'post repost' => ['community_post_reposts', 'post_id'],
        ];
    }

    private function createPost(User $author): int
    {
        return DB::table('community_posts')->insertGetId([
            'author_id' => $author->id,
            'status' => 'published',
            'visibility' => 'public',
            'body' => 'A community post',
            'published_at' => now(),
        ]);
    }

    private function createComment(int $postId, User $author, ?int $parentId = null): int
    {
        return DB::table('community_comments')->insertGetId([
            'post_id' => $postId,
            'author_id' => $author->id,
            'parent_id' => $parentId,
            'body' => 'A comment',
        ]);
    }

    /**
     * @return array{owner_id: int, post_id: int, storage_disk: string, storage_path: string, mime_type: string, size: int, sort_order: int}
     */
    private function imageAttributes(User $owner, int $postId, string $path, int $sortOrder): array
    {
        return [
            'owner_id' => $owner->id,
            'post_id' => $postId,
            'storage_disk' => 'private',
            'storage_path' => $path,
            'mime_type' => 'image/jpeg',
            'size' => 1024,
            'sort_order' => $sortOrder,
        ];
    }
}
