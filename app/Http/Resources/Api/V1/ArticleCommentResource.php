<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Models\ArticleComment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ArticleComment */
final class ArticleCommentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $author = $this->author;

        return [
            'id' => $this->id,
            'article_id' => $this->article_id,
            'author' => $author === null ? null : [
                'id' => $author->id,
                'username' => $author->username,
                'full_name' => $author->full_name,
                'avatar_url' => $author->profileImageUrl('avatar'),
            ],
            'body' => $this->body,
            'like_count' => $this->like_count,
            'dislike_count' => $this->dislike_count,
            'my_vote' => (int) ($this->my_vote ?? 0),
            'is_mine' => $this->author_id !== null && $this->author_id === $request->user()?->getKey(),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
