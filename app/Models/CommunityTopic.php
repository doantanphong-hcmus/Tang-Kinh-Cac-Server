<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\CommunityTopicFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable(['slug', 'name'])]
class CommunityTopic extends Model
{
    /** @use HasFactory<CommunityTopicFactory> */
    use HasFactory;

    /** @return BelongsToMany<CommunityPost, $this> */
    public function posts(): BelongsToMany
    {
        return $this->belongsToMany(CommunityPost::class, 'community_post_topic', 'topic_id', 'post_id');
    }
}
