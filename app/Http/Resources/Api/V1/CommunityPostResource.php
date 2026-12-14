<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\BookStatus;
use App\Models\CommunityPost;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CommunityPost */
final class CommunityPostResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $book = $this->book;

        return [
            'id' => $this->id,
            'author' => [
                'id' => $this->author->id,
                'username' => $this->author->username,
                'full_name' => $this->author->full_name,
                'avatar_url' => $this->author->profileImageUrl('avatar'),
            ],
            'status' => $this->status,
            'visibility' => $this->visibility,
            'body' => $this->body,
            'book' => $book !== null && $book->status === BookStatus::Published ? [
                'id' => $book->id,
                'slug' => $book->slug,
                'title' => $book->title,
            ] : null,
            'topics' => $this->topics->map(fn ($topic): array => [
                'slug' => $topic->slug,
                'name' => $topic->name,
            ])->all(),
            'images' => $this->images
                ->where('storage_disk', 'community')
                ->map(fn ($image): array => [
                    'id' => $image->id,
                    'url' => route('community.images.download', ['image' => $image]),
                ])->values()->all(),
            'like_count' => (int) ($this->like_count ?? 0),
            'comment_count' => (int) ($this->comment_count ?? 0),
            'repost_count' => (int) ($this->repost_count ?? 0),
            'is_liked' => (bool) ($this->is_liked ?? false),
            'is_saved' => (bool) ($this->is_saved ?? false),
            'is_reposted' => (bool) ($this->is_reposted ?? false),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
