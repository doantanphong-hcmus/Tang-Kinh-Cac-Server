<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Articles\PublishArticle;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ListCommunityPostsRequest;
use App\Http\Requests\Api\V1\PublishArticleRequest;
use App\Http\Requests\Api\V1\SaveArticleProgressRequest;
use App\Http\Requests\Api\V1\SearchCommunityPostsRequest;
use App\Http\Requests\Api\V1\SetArticleVisibilityRequest;
use App\Http\Resources\Api\V1\ArticleCollection;
use App\Http\Resources\Api\V1\ArticleResource;
use App\Models\Article;
use App\Models\ArticleComment;
use App\Models\ArticleImage;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class ArticleController extends Controller
{
    private const FEATURED_LIMIT = 10;

    public function index(ListCommunityPostsRequest $request): ArticleCollection
    {
        return new ArticleCollection($this->newestFirst($this->articlesFor($request->user()))
            ->paginate($request->integer('per_page', 20)));
    }

    public function featured(Request $request): AnonymousResourceCollection
    {
        return ArticleResource::collection($this->newestFirst($this->articlesFor($request->user()))
            ->where('is_featured', true)
            ->limit(self::FEATURED_LIMIT)
            ->get());
    }

    public function following(ListCommunityPostsRequest $request): ArticleCollection
    {
        return new ArticleCollection($this->newestFirst($this->articlesFor($request->user()))
            // A user never follows themselves, so the caller's own articles never appear here.
            ->whereIn('author_id', DB::table('community_follows')
                ->select('followed_id')->where('follower_id', $request->user()->getKey()))
            ->paginate($request->integer('per_page', 20)));
    }

    public function search(SearchCommunityPostsRequest $request): ArticleCollection
    {
        return new ArticleCollection($this->newestFirst($this->articlesFor($request->user()))
            ->search($request->string('q')->toString())
            ->paginate($request->integer('per_page', 20)));
    }

    public function show(Request $request, Article $article): ArticleResource
    {
        return $this->detailFor($article, $request->user());
    }

    public function store(PublishArticleRequest $request, PublishArticle $publishArticle): JsonResponse
    {
        /** @var array{title: string, subtitle?: string|null, body: string, cover_image?: string|null, visibility?: string} $input */
        $input = $request->validated();
        $idempotencyKey = $request->header('Idempotency-Key');
        $article = $publishArticle->handle($request->user(), $input, is_string($idempotencyKey) && $idempotencyKey !== '' ? mb_substr($idempotencyKey, 0, 100) : null);

        return $this->detailFor($article, $request->user())->response()->setStatusCode(201);
    }

    public function update(PublishArticleRequest $request, Article $article, PublishArticle $publishArticle): ArticleResource
    {
        /** @var array{title: string, subtitle?: string|null, body: string, cover_image?: string|null} $input */
        $input = $request->validated();
        $publishArticle->update($article, $input);

        return $this->detailFor($article, $request->user());
    }

    public function setVisibility(SetArticleVisibilityRequest $request, Article $article): ArticleResource
    {
        $article->update(['visibility' => $request->validated('visibility')]);

        return $this->detailFor($article, $request->user());
    }

    /**
     * The database cascades to images, comments, votes, reports and progress; only the files are left to remove.
     */
    public function destroy(Request $request, Article $article): Response
    {
        abort_unless($article->author_id === $request->user()->getKey(), 403);
        $imagePaths = $article->images->map(fn (ArticleImage $image): string => $image->storagePath())->all();
        $article->delete();
        Storage::disk('community')->delete($imagePaths);

        return response()->noContent();
    }

    /**
     * Keeps the latest position, not the highest: the reader reopens where they left off.
     */
    public function saveProgress(SaveArticleProgressRequest $request, Article $article): Response
    {
        DB::table('article_progress')->upsert([[
            'user_id' => $request->user()->getKey(),
            'article_id' => $article->getKey(),
            'percent' => $request->integer('percent'),
            'updated_at' => now(),
        ]], ['user_id', 'article_id'], ['percent', 'updated_at']);

        return response()->noContent();
    }

    private function detailFor(Article $article, User $viewer): ArticleResource
    {
        return new ArticleResource($this->articlesFor($viewer)->with('images')->findOrFail($article->getKey()));
    }

    /**
     * @return Builder<Article>
     */
    private function articlesFor(User $viewer): Builder
    {
        return Article::query()
            ->visibleTo($viewer)
            ->with([
                'coverImage',
                'author' => fn (BelongsTo $authors): BelongsTo => $authors->withWriterFields($viewer),
            ])
            ->addSelect(['comment_count' => ArticleComment::query()
                ->visibleTo($viewer)
                ->selectRaw('count(*)')
                ->whereColumn('article_comments.article_id', 'articles.id')])
            ->addSelect(['progress_percent' => DB::table('article_progress')
                ->select('percent')
                ->whereColumn('article_progress.article_id', 'articles.id')
                ->where('article_progress.user_id', $viewer->getKey())]);
    }

    /**
     * @param  Builder<Article>  $query
     * @return Builder<Article>
     */
    private function newestFirst(Builder $query): Builder
    {
        return $query->orderByDesc('published_at')->orderByDesc('id');
    }
}
