<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\ArticleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * @property Carbon $published_at
 * @property bool $is_featured
 */
#[Fillable([
    'author_id',
    'title',
    'subtitle',
    'body',
    'plain_text',
    'excerpt',
    'reading_minutes',
    'cover_image_id',
    'is_featured',
    'idempotency_key',
    'published_at',
    'visibility',
])]
class Article extends Model
{
    /** @use HasFactory<ArticleFactory> */
    use HasFactory;

    /**
     * Another user's private article is a 404 on every route, before any author check or validation can reveal it.
     */
    public function resolveRouteBinding($value, $field = null): ?self
    {
        return self::query()->visibleTo(Auth::user())->where($field ?? $this->getRouteKeyName(), $value)->first();
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /** @return BelongsTo<ArticleImage, $this> */
    public function coverImage(): BelongsTo
    {
        return $this->belongsTo(ArticleImage::class, 'cover_image_id');
    }

    /** @return HasMany<ArticleImage, $this> */
    public function images(): HasMany
    {
        return $this->hasMany(ArticleImage::class)->orderBy('id');
    }

    /** @return HasMany<ArticleComment, $this> */
    public function comments(): HasMany
    {
        return $this->hasMany(ArticleComment::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'published_at' => 'datetime',
            'is_featured' => 'boolean',
            'reading_minutes' => 'integer',
        ];
    }

    /**
     * Public articles and the viewer's own.
     *
     * @param  Builder<Article>  $query
     * @return Builder<Article>
     */
    #[Scope]
    protected function visibleTo(Builder $query, ?User $viewer): Builder
    {
        return $query->where(fn (Builder $query): Builder => $query
            ->where('articles.visibility', 'public')
            ->orWhere('articles.author_id', $viewer?->getKey()));
    }

    /**
     * Accent-insensitive match on title, subtitle, author name and the body's plain text.
     *
     * @param  Builder<Article>  $query
     * @return Builder<Article>
     */
    #[Scope]
    protected function search(Builder $query, string $term): Builder
    {
        $pattern = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($term)).'%';

        // shortcut: unaccent ILIKE scans every article, add a trigram/search-vector index when the table grows.
        return $query->where(function (Builder $query) use ($pattern): void {
            $query->whereRaw("unaccent(articles.title) ILIKE unaccent(?) ESCAPE '\\'", [$pattern])
                ->orWhereRaw("unaccent(articles.subtitle) ILIKE unaccent(?) ESCAPE '\\'", [$pattern])
                ->orWhereRaw("unaccent(articles.plain_text) ILIKE unaccent(?) ESCAPE '\\'", [$pattern])
                ->orWhereHas('author', fn (Builder $authors): Builder => $authors
                    ->whereRaw("unaccent(users.full_name) ILIKE unaccent(?) ESCAPE '\\'", [$pattern]));
        });
    }
}
