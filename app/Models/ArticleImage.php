<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\ArticleImageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\URL;

#[Fillable(['owner_id', 'article_id', 'name', 'mime_type', 'size'])]
class ArticleImage extends Model
{
    /** @use HasFactory<ArticleImageFactory> */
    use HasFactory;

    public function getRouteKeyName(): string
    {
        return 'name';
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** @return BelongsTo<Article, $this> */
    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }

    public function storagePath(): string
    {
        return "articles/{$this->name}";
    }

    /**
     * Signed path-only and without expiry, like avatars, so image caches keep working across restarts and host changes.
     *
     * @return array{name: string, url: string}
     */
    public function toPublicArray(): array
    {
        return [
            'name' => $this->name,
            'url' => url(URL::signedRoute('article-images.show', ['image' => $this->name], absolute: false)),
        ];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['size' => 'integer'];
    }
}
