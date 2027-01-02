<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Models\Article;
use App\Models\ArticleImage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Article */
final class ArticleResource extends JsonResource
{
    /**
     * Lists leave out body and images; they are included when the images relation is loaded.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isDetail = $this->relationLoaded('images');

        return [
            'id' => $this->id,
            'title' => $this->title,
            'subtitle' => $this->subtitle,
            'excerpt' => $this->excerpt,
            'reading_minutes' => $this->reading_minutes,
            'body' => $this->when($isDetail, fn (): string => $this->body),
            'cover_image' => $this->coverImage?->toPublicArray(),
            'images' => $this->when($isDetail, fn (): array => $this->images
                ->filter(fn (ArticleImage $image): bool => str_contains($this->body, "]({$image->name})"))
                ->map(fn (ArticleImage $image): array => $image->toPublicArray())
                ->values()->all()),
            'author' => new ArticleWriterResource($this->author),
            'visibility' => $this->visibility,
            'is_featured' => $this->is_featured,
            'is_mine' => $this->author_id === $request->user()?->getKey(),
            'comment_count' => (int) ($this->comment_count ?? 0),
            'progress_percent' => (int) ($this->progress_percent ?? 0),
            'published_at' => $this->published_at->toISOString(),
        ];
    }
}
