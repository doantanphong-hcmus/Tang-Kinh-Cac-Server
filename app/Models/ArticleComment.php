<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\ArticleCommentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * @property int $like_count
 * @property int $dislike_count
 * @property float $score
 * @property Carbon|null $hidden_at
 */
#[Fillable(['article_id', 'author_id', 'body', 'like_count', 'dislike_count', 'score', 'hidden_at'])]
class ArticleComment extends Model
{
    /** @use HasFactory<ArticleCommentFactory> */
    use HasFactory;

    /** Distinct reporters after which a comment is hidden for everyone pending review. */
    public const AUTO_HIDE_REPORTS = 5;

    /**
     * Lower bound of the 95% Wilson score interval (Evan Miller, "How Not To Sort By Average Rating").
     */
    public static function wilsonScore(int $likes, int $dislikes): float
    {
        $votes = $likes + $dislikes;

        if ($votes === 0) {
            return 0.0;
        }

        $z = 1.96;
        $positive = $likes / $votes;

        return ($positive + $z * $z / (2 * $votes) - $z * sqrt(($positive * (1 - $positive) + $z * $z / (4 * $votes)) / $votes))
            / (1 + $z * $z / $votes);
    }

    /**
     * Comments on another user's private article are a 404 on every route.
     */
    public function resolveRouteBinding($value, $field = null): ?self
    {
        return self::query()
            ->whereHas('article', fn (Builder $articles): Builder => $articles->visibleTo(Auth::user()))
            ->where($field ?? $this->getRouteKeyName(), $value)
            ->first();
    }

    /** @return BelongsTo<Article, $this> */
    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'like_count' => 'integer',
            'dislike_count' => 'integer',
            'score' => 'float',
            'hidden_at' => 'datetime',
        ];
    }

    /**
     * Not hidden by moderation and not reported by the viewer.
     *
     * @param  Builder<ArticleComment>  $query
     * @return Builder<ArticleComment>
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $viewer): Builder
    {
        return $query->whereNull('article_comments.hidden_at')
            ->whereNotExists(fn (QueryBuilder $reports): QueryBuilder => $reports->from('article_comment_reports')
                ->whereColumn('article_comment_reports.comment_id', 'article_comments.id')
                ->where('article_comment_reports.reporter_id', $viewer->getKey()));
    }
}
