<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\CommunityNotificationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/** @property Carbon|null $read_at */
#[Fillable(['recipient_id', 'actor_id', 'type', 'post_id', 'comment_id', 'read_at'])]
class CommunityNotification extends Model
{
    /** @use HasFactory<CommunityNotificationFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    /** @return BelongsTo<User, $this> */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /** @return BelongsTo<CommunityPost, $this> */
    public function post(): BelongsTo
    {
        return $this->belongsTo(CommunityPost::class, 'post_id');
    }

    /** @return BelongsTo<CommunityComment, $this> */
    public function comment(): BelongsTo
    {
        return $this->belongsTo(CommunityComment::class, 'comment_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['read_at' => 'datetime'];
    }

    /**
     * @param  Builder<CommunityNotification>  $query
     * @return Builder<CommunityNotification>
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $viewer): Builder
    {
        return $query->where('recipient_id', $viewer->getKey());
    }
}
