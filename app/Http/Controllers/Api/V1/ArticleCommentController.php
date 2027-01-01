<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ListCommunityPostsRequest;
use App\Http\Requests\Api\V1\ReportArticleCommentRequest;
use App\Http\Requests\Api\V1\VoteArticleCommentRequest;
use App\Http\Requests\Api\V1\WriteArticleCommentRequest;
use App\Http\Resources\Api\V1\ArticleCommentCollection;
use App\Http\Resources\Api\V1\ArticleCommentResource;
use App\Models\Article;
use App\Models\ArticleComment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ArticleCommentController extends Controller
{
    /**
     * The caller's own comments first (newest first), then by Wilson lower bound.
     */
    public function index(ListCommunityPostsRequest $request, Article $article): ArticleCommentCollection
    {
        $viewerId = $request->user()->getKey();

        return new ArticleCommentCollection($this->commentsFor($request->user())
            ->where('article_id', $article->getKey())
            ->orderByRaw('CASE WHEN article_comments.author_id = ? THEN 0 ELSE 1 END', [$viewerId])
            ->orderByRaw('CASE WHEN article_comments.author_id = ? THEN article_comments.created_at END DESC NULLS LAST', [$viewerId])
            ->orderByDesc('score')
            ->orderBy('dislike_count')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 20)));
    }

    public function store(WriteArticleCommentRequest $request, Article $article): JsonResponse
    {
        $comment = ArticleComment::query()->create([
            'article_id' => $article->getKey(),
            'author_id' => $request->user()->getKey(),
            'body' => $request->string('body')->trim()->toString(),
        ]);

        return $this->resourceFor($comment, $request->user())->response()->setStatusCode(201);
    }

    public function vote(VoteArticleCommentRequest $request, ArticleComment $comment): ArticleCommentResource
    {
        return $this->castVote($request->user(), $comment, $request->integer('value'));
    }

    public function unvote(Request $request, ArticleComment $comment): ArticleCommentResource
    {
        return $this->castVote($request->user(), $comment, 0);
    }

    /**
     * Re-reporting replaces the earlier report; enough distinct reporters hide the comment for everyone.
     */
    public function report(ReportArticleCommentRequest $request, ArticleComment $comment): Response
    {
        $reporter = $request->user();
        // Only moderation hides it here: the reporter no longer sees it, yet may still change their report.
        abort_if($comment->hidden_at !== null, 404);
        $this->ensureNotOwn($comment, $reporter, 'You cannot report your own comment.');

        DB::transaction(function () use ($request, $comment, $reporter): void {
            DB::table('article_comment_reports')->upsert([[
                'comment_id' => $comment->getKey(),
                'reporter_id' => $reporter->getKey(),
                'reason' => $request->string('reason')->toString(),
                'detail' => $request->input('detail'),
                'created_at' => now(),
                'updated_at' => now(),
            ]], ['comment_id', 'reporter_id'], ['reason', 'detail', 'updated_at']);

            if (DB::table('article_comment_reports')->where('comment_id', $comment->getKey())->count() >= ArticleComment::AUTO_HIDE_REPORTS) {
                ArticleComment::query()->whereKey($comment->getKey())->whereNull('hidden_at')->update(['hidden_at' => now()]);
            }
        });

        return response()->noContent();
    }

    /**
     * @param  -1|0|1|int  $value  0 removes the vote
     */
    private function castVote(User $voter, ArticleComment $comment, int $value): ArticleCommentResource
    {
        abort_unless($this->commentsFor($voter)->whereKey($comment->getKey())->exists(), 404);
        $this->ensureNotOwn($comment, $voter, 'You cannot vote on your own comment.');

        DB::transaction(function () use ($voter, $comment, $value): void {
            $locked = ArticleComment::query()->lockForUpdate()->findOrFail($comment->getKey());
            $votes = DB::table('article_comment_votes')->where('comment_id', $locked->getKey())->where('user_id', $voter->getKey());
            $previous = (int) ($votes->value('value') ?? 0);

            if ($previous === $value) {
                return;
            }

            if ($value === 0) {
                $votes->delete();
            } else {
                DB::table('article_comment_votes')->upsert([[
                    'comment_id' => $locked->getKey(),
                    'user_id' => $voter->getKey(),
                    'value' => $value,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]], ['comment_id', 'user_id'], ['value', 'updated_at']);
            }

            // Counts move by delta, so a deleted voter's vote stays counted and seeded totals need no vote rows.
            $locked->like_count += ($value === 1 ? 1 : 0) - ($previous === 1 ? 1 : 0);
            $locked->dislike_count += ($value === -1 ? 1 : 0) - ($previous === -1 ? 1 : 0);
            $locked->score = ArticleComment::wilsonScore($locked->like_count, $locked->dislike_count);
            $locked->save();
        });

        return $this->resourceFor($comment, $voter);
    }

    private function ensureNotOwn(ArticleComment $comment, User $viewer, string $ownMessage): void
    {
        if ($comment->author_id === $viewer->getKey()) {
            throw ValidationException::withMessages(['comment' => $ownMessage]);
        }
    }

    private function resourceFor(ArticleComment $comment, User $viewer): ArticleCommentResource
    {
        return new ArticleCommentResource($this->commentsFor($viewer)->findOrFail($comment->getKey()));
    }

    /**
     * @return Builder<ArticleComment>
     */
    private function commentsFor(User $viewer): Builder
    {
        return ArticleComment::query()
            ->visibleTo($viewer)
            ->with('author')
            ->select('article_comments.*')
            ->addSelect(['my_vote' => DB::table('article_comment_votes')
                ->select('value')
                ->whereColumn('article_comment_votes.comment_id', 'article_comments.id')
                ->where('article_comment_votes.user_id', $viewer->getKey())]);
    }
}
