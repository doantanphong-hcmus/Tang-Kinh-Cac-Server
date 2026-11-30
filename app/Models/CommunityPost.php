<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\CommunityPostFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/** @property Carbon|null $published_at */
#[Fillable(['author_id', 'book_id', 'status', 'visibility', 'body', 'published_at'])]
class CommunityPost extends Model
{
    /** @use HasFactory<CommunityPostFactory> */
    use HasFactory;

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /** @return BelongsTo<Book, $this> */
    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }

    /** @return HasMany<CommunityComment, $this> */
    public function comments(): HasMany
    {
        return $this->hasMany(CommunityComment::class, 'post_id');
    }

    /** @return HasMany<CommunityComment, $this> */
    public function liveComments(): HasMany
    {
        return $this->comments()->whereNull('deleted_at');
    }

    /** @return HasMany<CommunityPostImage, $this> */
    public function images(): HasMany
    {
        return $this->hasMany(CommunityPostImage::class, 'post_id')->orderBy('sort_order');
    }

    /** @return BelongsToMany<CommunityTopic, $this> */
    public function topics(): BelongsToMany
    {
        return $this->belongsToMany(CommunityTopic::class, 'community_post_topic', 'post_id', 'topic_id');
    }

    /** @return BelongsToMany<User, $this> */
    public function likes(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'community_post_likes', 'post_id', 'user_id');
    }

    /** @return BelongsToMany<User, $this> */
    public function saves(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'community_post_saves', 'post_id', 'user_id');
    }

    /** @return BelongsToMany<User, $this> */
    public function reposts(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'community_post_reposts', 'post_id', 'user_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['published_at' => 'datetime'];
    }

    /**
     * @param  Builder<CommunityPost>  $query
     * @return Builder<CommunityPost>
     */
    #[Scope]
    protected function publiclyVisible(Builder $query): Builder
    {
        return $query->where('status', 'published')->where('visibility', 'public');
    }

    /**
     * Accent-insensitive body match, the same approach as the book catalog search.
     *
     * @param  Builder<CommunityPost>  $query
     * @return Builder<CommunityPost>
     */
    #[Scope]
    protected function search(Builder $query, string $term): Builder
    {
        $pattern = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($term)).'%';

        // shortcut: unaccent ILIKE scans every public post, add a trigram/search-vector index when the table grows.
        return $query->whereRaw("unaccent(community_posts.body) ILIKE unaccent(?) ESCAPE '\\'", [$pattern]);
    }

    /**
     * @param  Builder<CommunityPost>  $query
     * @return Builder<CommunityPost>
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $viewer): Builder
    {
        return $query->where(function (Builder $query) use ($viewer): void {
            $query->where('author_id', $viewer->getKey())
                ->orWhere(function (Builder $query): void {
                    $query->where('status', 'published')->where('visibility', 'public');
                });
        });
    }
}
