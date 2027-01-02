<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ListCommunityPostsRequest;
use App\Http\Requests\Api\V1\SearchCommunityPostsRequest;
use App\Http\Resources\Api\V1\ArticleWriterCollection;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Writers are users with at least one article the viewer may see; following one is the Community follow.
 */
final class ArticleWriterController extends Controller
{
    public function search(SearchCommunityPostsRequest $request): ArticleWriterCollection
    {
        $pattern = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($request->string('q')->toString())).'%';

        return new ArticleWriterCollection($this->writersFor($request->user())
            ->where(fn (Builder $query): Builder => $query
                ->whereRaw("unaccent(users.full_name) ILIKE unaccent(?) ESCAPE '\\'", [$pattern])
                ->orWhereRaw("users.username ILIKE ? ESCAPE '\\'", [$pattern]))
            ->paginate($request->integer('per_page', 20)));
    }

    public function suggested(ListCommunityPostsRequest $request): ArticleWriterCollection
    {
        $viewer = $request->user();

        return new ArticleWriterCollection($this->writersFor($viewer)
            ->whereKeyNot($viewer->getKey())
            ->whereDoesntHave('followers', fn (Builder $followers): Builder => $followers
                ->where('community_follows.follower_id', $viewer->getKey()))
            ->paginate($request->integer('per_page', 20)));
    }

    /**
     * @return Builder<User>
     */
    private function writersFor(User $viewer): Builder
    {
        return User::query()
            ->whereHas('articles', fn (Builder $articles): Builder => $articles->visibleTo($viewer))
            ->withWriterFields($viewer)
            ->orderByDesc('article_count')
            ->orderBy('id');
    }
}
