<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Models\CommunityComment;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CommunityComment */
final class CommunityCommentResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isDeleted = $this->deleted_at !== null;
        $parent = $this->parent;

        return [
            'id' => $this->id,
            'post_id' => $this->post_id,
            'parent_id' => $this->parent_id,
            'reply_to_author' => $isDeleted || $parent === null || $parent->deleted_at !== null
                ? null
                : $this->authorSummary($parent->author),
            'author' => $isDeleted ? null : $this->authorSummary($this->author),
            'body' => $isDeleted ? null : $this->body,
            'is_deleted' => $isDeleted,
            'like_count' => (int) ($this->like_count ?? 0),
            'reply_count' => (int) ($this->reply_count ?? 0),
            'replies' => $this->whenLoaded('replies', fn () => self::collection($this->replies), []),
            'is_liked' => (bool) ($this->is_liked ?? false),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }

    /** @return array{id: int, username: string, full_name: string, avatar_url: string|null} */
    private function authorSummary(User $author): array
    {
        return [
            'id' => $author->id,
            'username' => $author->username,
            'full_name' => $author->full_name,
            'avatar_url' => $author->profileImageUrl('avatar'),
        ];
    }
}
