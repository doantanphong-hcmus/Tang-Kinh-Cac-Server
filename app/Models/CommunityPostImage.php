<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\CommunityPostImageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['owner_id', 'post_id', 'storage_disk', 'storage_path', 'mime_type', 'size', 'sort_order'])]
class CommunityPostImage extends Model
{
    /** @use HasFactory<CommunityPostImageFactory> */
    use HasFactory;

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** @return BelongsTo<CommunityPost, $this> */
    public function post(): BelongsTo
    {
        return $this->belongsTo(CommunityPost::class, 'post_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['size' => 'integer', 'sort_order' => 'integer'];
    }

    /**
     * @param  Builder<CommunityPostImage>  $query
     * @return Builder<CommunityPostImage>
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $viewer): Builder
    {
        return $query->where(function (Builder $query) use ($viewer): void {
            $query->where(function (Builder $query) use ($viewer): void {
                $query->whereNull('post_id')->where('owner_id', $viewer->getKey());
            })->orWhereHas('post', fn (Builder $posts): Builder => $posts->visibleTo($viewer));
        });
    }
}
