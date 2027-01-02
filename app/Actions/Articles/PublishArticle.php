<?php

declare(strict_types=1);

namespace App\Actions\Articles;

use App\Models\Article;
use App\Models\ArticleImage;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Publishes or edits an article and attaches the author's uploaded images it names.
 * A repeated Idempotency-Key from the same author returns the first article instead of a second one.
 */
final class PublishArticle
{
    private const MIN_WORDS = 50;

    private const MAX_IMAGES = 20;

    public function __construct(private readonly ParseArticleMarkup $parseArticleMarkup) {}

    /**
     * @param  array{title: string, subtitle?: string|null, body: string, cover_image?: string|null, visibility?: string}  $input
     */
    public function handle(User $author, array $input, ?string $idempotencyKey): Article
    {
        $existing = $this->previous($author, $idempotencyKey);
        if ($existing !== null) {
            return $existing;
        }

        [$content, $imageNames] = $this->parse($input);

        try {
            return DB::transaction(function () use ($author, $input, $idempotencyKey, $content, $imageNames): Article {
                $coverName = $input['cover_image'] ?? null;
                $images = $this->lockUsableImages($author->getKey(), $imageNames, $coverName);

                $article = Article::query()->create([
                    ...$content,
                    'author_id' => $author->getKey(),
                    'cover_image_id' => $coverName === null ? null : $images->get($coverName)?->getKey(),
                    'visibility' => $input['visibility'] ?? 'public',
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

    /**
     * Replaces the whole content, so a missing subtitle or cover is removed. Images no longer used are
     * detached, and the daily prune deletes them.
     *
     * @param  array{title: string, subtitle?: string|null, body: string, cover_image?: string|null}  $input
     */
    public function update(Article $article, array $input): void
    {
        [$content, $imageNames] = $this->parse($input);

        DB::transaction(function () use ($article, $input, $content, $imageNames): void {
            $locked = Article::query()->lockForUpdate()->findOrFail($article->getKey());
            $coverName = $input['cover_image'] ?? null;
            $images = $this->lockUsableImages($locked->author_id, $imageNames, $coverName, $locked);

            $locked->update([
                ...$content,
                'cover_image_id' => $coverName === null ? null : $images->get($coverName)?->getKey(),
            ]);
            $locked->images()->whereKeyNot($images->modelKeys())->update(['article_id' => null]);
            ArticleImage::query()->whereKey($images->modelKeys())->update(['article_id' => $locked->getKey()]);
        });
    }

    /**
     * @param  array{title: string, subtitle?: string|null, body: string, cover_image?: string|null}  $input
     * @return array{array{title: string, subtitle: string, body: string, plain_text: string, excerpt: string, reading_minutes: int}, list<string>}
     */
    private function parse(array $input): array
    {
        $subtitle = trim($input['subtitle'] ?? '');
        $body = trim($input['body']);
        $parsed = $this->parseArticleMarkup->handle($body, $subtitle);

        if ($parsed['words'] < self::MIN_WORDS) {
            throw ValidationException::withMessages(['body' => 'The body must contain at least '.self::MIN_WORDS.' words.']);
        }
        if (count($parsed['image_names']) > self::MAX_IMAGES) {
            throw ValidationException::withMessages(['body' => 'The body may reference at most '.self::MAX_IMAGES.' images.']);
        }

        return [[
            'title' => trim($input['title']),
            'subtitle' => $subtitle,
            'body' => $body,
            'plain_text' => $parsed['plain_text'],
            'excerpt' => $parsed['excerpt'],
            'reading_minutes' => $parsed['reading_minutes'],
        ], $parsed['image_names']];
    }

    private function previous(User $author, ?string $idempotencyKey): ?Article
    {
        if ($idempotencyKey === null) {
            return null;
        }

        return Article::query()->where('author_id', $author->getKey())->where('idempotency_key', $idempotencyKey)->first();
    }

    /**
     * Usable means the author's own and unattached, or already attached to the article being edited.
     *
     * @param  list<string>  $bodyNames
     * @return Collection<string, ArticleImage>
     */
    private function lockUsableImages(int $authorId, array $bodyNames, ?string $coverName, ?Article $article = null): Collection
    {
        $images = ArticleImage::query()
            ->where('owner_id', $authorId)
            ->where(fn (Builder $query): Builder => $query->whereNull('article_id')
                ->when($article !== null, fn (Builder $query): Builder => $query->orWhere('article_id', $article?->getKey())))
            ->whereIn('name', [...$bodyNames, ...($coverName === null ? [] : [$coverName])])
            ->lockForUpdate()
            ->get()
            ->keyBy('name');

        if (array_diff($bodyNames, $images->keys()->all()) !== []) {
            throw ValidationException::withMessages(['body' => 'Every image must be one of your uploaded article images.']);
        }
        if ($coverName !== null && ! $images->has($coverName)) {
            throw ValidationException::withMessages(['cover_image' => 'The cover must be one of your uploaded article images.']);
        }

        return $images;
    }
}
