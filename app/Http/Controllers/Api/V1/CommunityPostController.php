<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BookNotFound;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ListCommunityPostsRequest;
use App\Http\Requests\Api\V1\WriteCommunityPostRequest;
use App\Http\Resources\Api\V1\CommunityPostCollection;
use App\Http\Resources\Api\V1\CommunityPostResource;
use App\Models\Book;
use App\Models\CommunityPost;
use App\Models\CommunityTopic;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class CommunityPostController extends Controller
{
    public function index(ListCommunityPostsRequest $request): CommunityPostCollection
    {
        return new CommunityPostCollection($this->postsFor($request->user())
            ->publiclyVisible()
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
        });

        return $this->resourceFor($post, $request->user());
    }

    public function destroy(Request $request, CommunityPost $post): Response
    {
        abort_unless($post->author_id === $request->user()->getKey(), 403);
        $post->delete();

        return response()->noContent();
    }

    /**
     * @return Builder<CommunityPost>
     */
    private function postsFor(User $viewer): Builder
    {
        return CommunityPost::query()
            ->with(['author', 'book', 'topics'])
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
}
