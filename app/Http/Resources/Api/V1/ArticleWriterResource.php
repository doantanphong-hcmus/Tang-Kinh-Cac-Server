<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin User */
final class ArticleWriterResource extends JsonResource
{
    /**
     * Expects article_count and is_following loaded by the query.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'username' => $this->username,
            'full_name' => $this->full_name,
            'avatar_url' => $this->profileImageUrl('avatar'),
            'article_count' => (int) ($this->article_count ?? 0),
            'is_following' => (bool) ($this->is_following ?? false),
        ];
    }
}
