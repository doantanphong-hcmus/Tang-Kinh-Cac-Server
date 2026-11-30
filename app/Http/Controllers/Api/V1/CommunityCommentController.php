<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ListCommunityPostsRequest;
use App\Http\Requests\Api\V1\WriteCommunityCommentRequest;
use App\Http\Resources\Api\V1\CommunityCommentCollection;
use App\Http\Resources\Api\V1\CommunityCommentResource;
use App\Models\CommunityComment;
use App\Models\CommunityNotification;
use App\Models\CommunityPost;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CommunityCommentController extends Controller
{
    public function index(ListCommunityPostsRequest $request, CommunityPost $post): CommunityCommentCollection
    {
        abort_unless(CommunityPost::query()->visibleTo($request->user())->whereKey($post->getKey())->exists(), 404);

        return new CommunityCommentCollection($this->threadFor($request->user())
            ->where('post_id', $post->getKey())
            ->whereNull('parent_id')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($request->integer('per_page', 20)));
    }

    public function replies(ListCommunityPostsRequest $request, CommunityComment $comment): CommunityCommentCollection
    {
        abort_unless(CommunityComment::query()->visibleTo($request->user())->whereKey($comment->getKey())->exists(), 404);

        return new CommunityCommentCollection($this->threadFor($request->user())
            ->where('parent_id', $comment->getKey())
            ->orderBy('created_at')->orderBy('id')
            ->paginate($request->integer('per_page', 20)));
    }

    public function store(WriteCommunityCommentRequest $request, CommunityPost $post): JsonResponse
    {
        $comment = DB::transaction(function () use ($request, $post): CommunityComment {
            $parentId = $request->validated('parent_id');
            // Lock the parent so a concurrent delete cannot remove it before the reply is inserted.
            $parent = $parentId === null ? null : CommunityComment::query()->where('post_id', $post->getKey())
                ->whereNull('deleted_at')->lockForUpdate()->find($parentId);

            if ($parentId !== null && $parent === null) {
                throw ValidationException::withMessages([
                    'parent_id' => 'The selected comment must be a live comment on this post.',
                ]);
            }

            $comment = CommunityComment::query()->create([
                'post_id' => $post->getKey(),
                'author_id' => $request->user()->getKey(),
                'parent_id' => $parentId,
                'body' => $request->validated('body'),
            ]);
            CommunityNotification::send(
                $parent->author_id ?? $post->author_id, $request->user(), $parent === null ? 'comment' : 'reply',
                $post->getKey(), $comment->getKey(),
            );

            return $comment;
        });

        return $this->resourceFor($comment, $request->user())->response()->setStatusCode(201);
    }

    public function update(WriteCommunityCommentRequest $request, CommunityComment $comment): CommunityCommentResource
    {
        $updated = CommunityComment::query()->whereKey($comment->getKey())->whereNull('deleted_at')
            ->update(['body' => $request->validated('body')]);
        abort_if($updated === 0, 404);

        return $this->resourceFor($comment, $request->user());
    }

    public function like(Request $request, CommunityComment $comment): CommunityCommentResource
    {
        DB::transaction(function () use ($request, $comment): void {
            $this->ensureLiveAndVisible($request->user(), $comment);
            $inserted = DB::table('community_comment_likes')->insertOrIgnore([
                'comment_id' => $comment->getKey(),
                'user_id' => $request->user()->getKey(),
            ]);

            if ($inserted > 0) {
                CommunityNotification::send(
                    $comment->author_id, $request->user(), 'comment_like', $comment->post_id, $comment->getKey(),
                );
            }
        });

        return $this->resourceFor($comment, $request->user());
    }

    public function unlike(Request $request, CommunityComment $comment): CommunityCommentResource
    {
        $comment->likes()->detach($request->user()->getKey());
        $this->ensureLiveAndVisible($request->user(), $comment);

        return $this->resourceFor($comment, $request->user());
    }

    public function destroy(Request $request, CommunityComment $comment): Response
    {
        $this->ensureLiveAndVisible($request->user(), $comment);
        abort_unless($comment->author_id === $request->user()->getKey(), 403);

        DB::transaction(function () use ($comment): void {
            $locked = CommunityComment::query()->whereNull('deleted_at')->lockForUpdate()->find($comment->getKey());

            if ($locked === null) {
                return;
            }

            if ($locked->replies()->exists()) {
                $locked->update(['body' => null, 'deleted_at' => now()]);
            } else {
                $locked->delete();
            }
        });

        return response()->noContent();
    }

    /**
     * Inside a transaction the shared lock holds off a concurrent delete until the caller's write is done.
     */
    private function ensureLiveAndVisible(User $viewer, CommunityComment $comment): void
    {
        abort_if(CommunityComment::query()->visibleTo($viewer)->whereNull('deleted_at')
            ->sharedLock()->find($comment->getKey()) === null, 404);
    }

    /**
     * @return Builder<CommunityComment>
     */
    private function threadFor(User $viewer): Builder
    {
        return CommunityComment::query()->withDetailsFor($viewer)->with([
            'replies' => fn (HasMany $replies): HasMany => $replies->withDetailsFor($viewer)
                ->orderBy('created_at')->orderBy('id')->limit(3),
        ]);
    }

    private function resourceFor(CommunityComment $comment, User $viewer): CommunityCommentResource
    {
        return new CommunityCommentResource($this->threadFor($viewer)->findOrFail($comment->getKey()));
    }
}
