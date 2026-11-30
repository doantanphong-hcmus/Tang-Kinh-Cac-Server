<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\CommunityCommentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/** @property Carbon|null $deleted_at */
#[Fillable(['post_id', 'author_id', 'parent_id', 'body', 'deleted_at'])]
class CommunityComment extends Model
{
    /** @use HasFactory<CommunityCommentFactory> */
    use HasFactory;

    /** @return BelongsTo<CommunityPost, $this> */
    public function post(): BelongsTo
    {
        return $this->belongsTo(CommunityPost::class, 'post_id');
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /** @return BelongsTo<CommunityComment, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<CommunityComment, $this> */
    public function replies(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** @return HasMany<CommunityComment, $this> */
    public function liveReplies(): HasMany
    {
        return $this->replies()->whereNull('deleted_at');
    }

    /** @return BelongsToMany<User, $this> */
    public function likes(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'community_comment_likes', 'comment_id', 'user_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['deleted_at' => 'datetime'];
    }

    /**
     * @param  Builder<CommunityComment>  $query
     * @return Builder<CommunityComment>
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $viewer): Builder
    {
        return $query->whereHas('post', fn (Builder $posts): Builder => $posts->visibleTo($viewer));
    }

    /**
     * @param  Builder<CommunityComment>  $query
     * @return Builder<CommunityComment>
     */
    #[Scope]
    protected function withDetailsFor(Builder $query, User $viewer): Builder
    {
        return $query->with(['author', 'parent.author'])
            ->withCount(['liveReplies as reply_count', 'likes as like_count'])
            ->withExists([
                'likes as is_liked' => fn (Builder $likes): Builder => $likes->where('users.id', $viewer->getKey()),
            ]);
    }
}
