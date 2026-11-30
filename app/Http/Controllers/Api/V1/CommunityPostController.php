<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BookNotFound;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ListCommunityPostsRequest;
use App\Http\Requests\Api\V1\SearchCommunityPostsRequest;
use App\Http\Requests\Api\V1\WriteCommunityPostRequest;
use App\Http\Resources\Api\V1\CommunityPostCollection;
use App\Http\Resources\Api\V1\CommunityPostResource;
use App\Models\Book;
use App\Models\CommunityNotification;
use App\Models\CommunityPost;
use App\Models\CommunityPostImage;
use App\Models\CommunityTopic;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class CommunityPostController extends Controller
{
    public function index(ListCommunityPostsRequest $request): CommunityPostCollection
    {
        return new CommunityPostCollection($this->postsFor($request->user())
            ->publiclyVisible()
            ->orderByDesc('published_at')->orderByDesc('id')
            ->paginate($request->integer('per_page', 20)));
    }

    public function followingFeed(ListCommunityPostsRequest $request): CommunityPostCollection
    {
        return new CommunityPostCollection($this->postsFor($request->user())
            ->publiclyVisible()
            ->whereIn('author_id', DB::table('community_follows')
                ->select('followed_id')->where('follower_id', $request->user()->getKey()))
            ->orderByDesc('published_at')->orderByDesc('id')
            ->paginate($request->integer('per_page', 20)));
    }

    public function search(SearchCommunityPostsRequest $request): CommunityPostCollection
    {
        return new CommunityPostCollection($this->postsFor($request->user())
            ->publiclyVisible()
            ->search($request->string('q')->toString())
            ->orderByDesc('published_at')->orderByDesc('id')
            ->paginate($request->integer('per_page', 20)));
    }

    public function topicPosts(ListCommunityPostsRequest $request, CommunityTopic $topic): CommunityPostCollection
    {
        return new CommunityPostCollection($this->postsFor($request->user())
            ->publiclyVisible()
            ->whereHas('topics', fn (Builder $topics): Builder => $topics->whereKey($topic->getKey()))
            ->orderByDesc('published_at')->orderByDesc('id')
            ->paginate($request->integer('per_page', 20)));
    }

    public function myPosts(ListCommunityPostsRequest $request): CommunityPostCollection
    {
        return new CommunityPostCollection($this->postsFor($request->user())
            ->where('author_id', $request->user()->getKey())
            ->where('status', 'published')
            ->orderByDesc('published_at')->orderByDesc('id')
            ->paginate($request->integer('per_page', 20)));
    }

    public function drafts(ListCommunityPostsRequest $request): CommunityPostCollection
    {
        return new CommunityPostCollection($this->postsFor($request->user())
            ->where('author_id', $request->user()->getKey())
            ->where('status', 'draft')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($request->integer('per_page', 20)));
    }

    public function authorPosts(ListCommunityPostsRequest $request, User $user): CommunityPostCollection
    {
        return new CommunityPostCollection($this->postsFor($request->user())
            ->publiclyVisible()
            ->where('author_id', $user->getKey())
            ->orderByDesc('published_at')->orderByDesc('id')
            ->paginate($request->integer('per_page', 20)));
    }

    public function store(WriteCommunityPostRequest $request): JsonResponse
    {
        $attributes = $request->validated();
        $this->ensurePublishedBook($attributes);

        $post = DB::transaction(function () use ($request, $attributes): CommunityPost {
            $post = CommunityPost::query()->create([
                'author_id' => $request->user()->getKey(),
                'book_id' => $attributes['book_id'] ?? null,
                'status' => $attributes['status'] ?? 'draft',
                'visibility' => $attributes['visibility'] ?? 'public',
                'body' => $attributes['body'] ?? null,
                'published_at' => ($attributes['status'] ?? 'draft') === 'published' ? now() : null,
            ]);
            $this->syncTopics($post, $attributes);
            $this->syncImages($post, $attributes);

            return $post;
        });

        return $this->resourceFor($post, $request->user())->response()->setStatusCode(201);
    }

    public function show(Request $request, CommunityPost $post): CommunityPostResource
    {
        $visible = $this->postsFor($request->user())
            ->visibleTo($request->user())
            ->findOrFail($post->getKey());

        return new CommunityPostResource($visible);
    }

    public function update(WriteCommunityPostRequest $request, CommunityPost $post): CommunityPostResource
    {
        $attributes = $request->validated();
        $this->ensurePublishedBook($attributes);

        DB::transaction(function () use ($post, $attributes): void {
            $post->fill(array_intersect_key($attributes, array_flip(['status', 'visibility', 'body', 'book_id'])));

            if ($post->isDirty('status') && $post->status === 'published') {
                $post->published_at = now();
            }

            $post->save();
            $this->syncTopics($post, $attributes);
            $this->syncImages($post, $attributes);
        });

        return $this->resourceFor($post, $request->user());
    }

    public function destroy(Request $request, CommunityPost $post): Response
    {
        abort_unless($post->author_id === $request->user()->getKey(), 403);
        $imagePaths = $post->images()->where('storage_disk', 'community')->pluck('storage_path')->all();
        $post->delete();
        Storage::disk('community')->delete($imagePaths);

        return response()->noContent();
    }

    /**
     * Idempotent like/save/repost; `$relation` comes from the route defaults.
     */
    public function addInteraction(Request $request, CommunityPost $post, string $relation): CommunityPostResource
    {
        DB::transaction(function () use ($request, $post, $relation): void {
            $visible = $this->lockInteractablePost($request->user(), $post);

            if ($relation === 'reposts' && $visible->visibility !== 'public') {
                throw ValidationException::withMessages(['post' => 'Only published public posts can be reposted.']);
            }

            $pivot = $post->{$relation}();
            $inserted = DB::table($pivot->getTable())->insertOrIgnore([
                $pivot->getForeignPivotKeyName() => $post->getKey(),
                $pivot->getRelatedPivotKeyName() => $request->user()->getKey(),
            ]);
            $type = ['likes' => 'post_like', 'reposts' => 'repost'][$relation] ?? null;

            if ($inserted > 0 && $type !== null) {
                CommunityNotification::send($visible->author_id, $request->user(), $type, $post->getKey());
            }
        });

        return $this->resourceFor($post, $request->user());
    }

    /**
     * Detach before the visibility check so a viewer can always clear their own row, even on a post now hidden from them.
     */
    public function removeInteraction(Request $request, CommunityPost $post, string $relation): CommunityPostResource
    {
        $post->{$relation}()->detach($request->user()->getKey());
        $this->lockInteractablePost($request->user(), $post);

        return $this->resourceFor($post, $request->user());
    }

    public function savedPosts(ListCommunityPostsRequest $request): CommunityPostCollection
    {
        $user = $request->user();

        return new CommunityPostCollection($this->postsFor($user)
            ->visibleTo($user)
            ->where('status', 'published')
            ->join('community_post_saves', 'community_post_saves.post_id', '=', 'community_posts.id')
            ->where('community_post_saves.user_id', $user->getKey())
            ->orderByDesc('community_post_saves.created_at')->orderByDesc('community_posts.id')
            ->paginate($request->integer('per_page', 20)));
    }

    /**
     * The shared lock holds off a concurrent post delete until the interaction row is inserted.
     */
    private function lockInteractablePost(User $viewer, CommunityPost $post): CommunityPost
    {
        $visible = CommunityPost::query()->visibleTo($viewer)
            ->where('status', 'published')->sharedLock()->find($post->getKey());
        abort_if($visible === null, 404);

        return $visible;
    }

    /**
     * @return Builder<CommunityPost>
     */
    private function postsFor(User $viewer): Builder
    {
        return CommunityPost::query()
            ->with(['author', 'book', 'topics', 'images'])
            ->withCount([
                'liveComments as comment_count',
                'likes as like_count',
                'reposts as repost_count',
            ])
            ->withExists([
                'likes as is_liked' => fn (Builder $query): Builder => $query->where('users.id', $viewer->getKey()),
                'saves as is_saved' => fn (Builder $query): Builder => $query->where('users.id', $viewer->getKey()),
                'reposts as is_reposted' => fn (Builder $query): Builder => $query->where('users.id', $viewer->getKey()),
            ]);
    }

    private function resourceFor(CommunityPost $post, User $viewer): CommunityPostResource
    {
        return new CommunityPostResource($this->postsFor($viewer)->findOrFail($post->getKey()));
    }

    /** @param array<string, mixed> $attributes */
    private function ensurePublishedBook(array $attributes): void
    {
        if (isset($attributes['book_id']) && ! Book::query()->visibleToReaders()->whereKey($attributes['book_id'])->exists()) {
            throw new BookNotFound;
        }
    }

    /** @param array<string, mixed> $attributes */
    private function syncTopics(CommunityPost $post, array $attributes): void
    {
        if (! array_key_exists('topic_slugs', $attributes)) {
            return;
        }

        $topicIds = CommunityTopic::query()->whereIn('slug', $attributes['topic_slugs'])->pluck('id')->all();
        $post->topics()->sync($topicIds);
    }

    /** @param array<string, mixed> $attributes */
    private function syncImages(CommunityPost $post, array $attributes): void
    {
        if (! array_key_exists('image_ids', $attributes)) {
            return;
        }

        $imageIds = $attributes['image_ids'];
        $images = CommunityPostImage::query()->whereIn('id', $imageIds)->lockForUpdate()->get()->keyBy('id');

        foreach ($imageIds as $imageId) {
            $image = $images->get($imageId);

            if ($image === null || $image->owner_id !== $post->author_id
                || $image->storage_disk !== 'community'
                || ($image->post_id !== null && $image->post_id !== $post->id)) {
                throw ValidationException::withMessages([
                    'image_ids' => 'The selected images must belong to you and be available for this post.',
                ]);
            }
        }

        CommunityPostImage::query()->where('post_id', $post->id)->update([
            'post_id' => null,
            'sort_order' => null,
        ]);

        foreach ($imageIds as $sortOrder => $imageId) {
            CommunityPostImage::query()->whereKey($imageId)->update([
                'post_id' => $post->id,
                'sort_order' => $sortOrder,
            ]);
        }
    }
}
