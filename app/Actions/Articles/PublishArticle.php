<?php

declare(strict_types=1);

namespace App\Actions\Articles;

use App\Models\Article;
use App\Models\ArticleImage;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Publishes an article at once and attaches the caller's uploaded images it names.
 * A repeated Idempotency-Key from the same author returns the first article instead of a second one.
 */
final class PublishArticle
{
    private const MIN_WORDS = 50;

    private const MAX_IMAGES = 20;

    public function __construct(private readonly ParseArticleMarkup $parseArticleMarkup) {}

    /**
     * @param  array{title: string, subtitle?: string|null, body: string, cover_image?: string|null}  $input
     */
    public function handle(User $author, array $input, ?string $idempotencyKey): Article
    {
        $existing = $this->previous($author, $idempotencyKey);
        if ($existing !== null) {
            return $existing;
        }

        $subtitle = trim($input['subtitle'] ?? '');
        $body = trim($input['body']);
        $parsed = $this->parseArticleMarkup->handle($body, $subtitle);

        if ($parsed['words'] < self::MIN_WORDS) {
            throw ValidationException::withMessages(['body' => 'The body must contain at least '.self::MIN_WORDS.' words.']);
        }
        if (count($parsed['image_names']) > self::MAX_IMAGES) {
            throw ValidationException::withMessages(['body' => 'The body may reference at most '.self::MAX_IMAGES.' images.']);
        }

        try {
            return DB::transaction(function () use ($author, $input, $idempotencyKey, $subtitle, $body, $parsed): Article {
                $coverName = $input['cover_image'] ?? null;
                $images = $this->lockOwnUnattachedImages($author, [...$parsed['image_names'], ...($coverName === null ? [] : [$coverName])]);

                if (array_diff($parsed['image_names'], $images->keys()->all()) !== []) {
                    throw ValidationException::withMessages(['body' => 'Every image must be one of your uploaded article images.']);
                }
                if ($coverName !== null && ! $images->has($coverName)) {
                    throw ValidationException::withMessages(['cover_image' => 'The cover must be one of your uploaded article images.']);
                }

                $article = Article::query()->create([
                    'author_id' => $author->getKey(),
                    'title' => trim($input['title']),
                    'subtitle' => $subtitle,
                    'body' => $body,
                    'plain_text' => $parsed['plain_text'],
                    'excerpt' => $parsed['excerpt'],
                    'reading_minutes' => $parsed['reading_minutes'],
                    'cover_image_id' => $coverName === null ? null : $images->get($coverName)?->getKey(),
                    'idempotency_key' => $idempotencyKey,
                    'published_at' => now(),
                ]);
                ArticleImage::query()->whereKey($images->modelKeys())->update(['article_id' => $article->getKey()]);

                return $article;
            });
        } catch (UniqueConstraintViolationException $exception) {
            // A parallel retry with the same key won the insert; hand back its article.
            return $this->previous($author, $idempotencyKey) ?? throw $exception;
        }
    }

    private function previous(User $author, ?string $idempotencyKey): ?Article
    {
        if ($idempotencyKey === null) {
            return null;
        }

        return Article::query()->where('author_id', $author->getKey())->where('idempotency_key', $idempotencyKey)->first();
    }

    /**
     * @param  list<string>  $names
     * @return Collection<string, ArticleImage>
     */
    private function lockOwnUnattachedImages(User $author, array $names): Collection
    {
        return ArticleImage::query()
            ->where('owner_id', $author->getKey())
            ->whereNull('article_id')
            ->whereIn('name', array_unique($names))
            ->lockForUpdate()
            ->get()
            ->keyBy('name');
    }
}
