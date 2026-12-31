<?php

declare(strict_types=1);

namespace App\Models;

use App\BookAccessLevel;
use App\BookFileType;
use App\BookStatus;
use App\Models\Concerns\HasTranslations;
use Database\Factories\BookFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property BookAccessLevel $access_level
 * @property int $active_audio_track_count
 * @property int|string|null $active_audio_total_duration_seconds
 * @property string $average_rating
 * @property Carbon|null $published_at
 * @property BookStatus $status
 */
#[Fillable([
    'author_id',
    'slug',
    'title',
    'original_title',
    'country',
    'original_language',
    'publication_period',
    'structure',
    'historical_setting',
    'synopsis',
    'access_level',
    'status',
    'average_rating',
    'review_count',
    'published_at',
    'price_vnd',
    'translations',
])]
class Book extends Model
{
    /** @use HasFactory<BookFactory> */
    use HasFactory, HasTranslations;

    /**
     * @return BelongsTo<Author, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(Author::class);
    }

    /**
     * @return BelongsToMany<Genre, $this>
     */
    public function genres(): BelongsToMany
    {
        return $this->belongsToMany(Genre::class);
    }

    /**
     * @return HasMany<BookAlternativeTitle, $this>
     */
    public function alternativeTitles(): HasMany
    {
        return $this->hasMany(BookAlternativeTitle::class);
    }

    /**
     * @return HasMany<BookKeyword, $this>
     */
    public function keywords(): HasMany
    {
        return $this->hasMany(BookKeyword::class);
    }

    /**
     * @return HasMany<BookFile, $this>
     */
    public function files(): HasMany
    {
        return $this->hasMany(BookFile::class);
    }

    /**
     * @return HasMany<BookOwnership, $this>
     */
    public function ownerships(): HasMany
    {
        return $this->hasMany(BookOwnership::class);
    }

    /**
     * Plan §6.1, the single access rule for catalog flags and media delivery.
     *
     * @return 'free'|'owned'|'vip'|null null when the reader cannot open the book
     */
    public function accessReasonFor(?User $user): ?string
    {
        if ($this->access_level === BookAccessLevel::Free) {
            return 'free';
        }

        if ($this->isOwnedBy($user)) {
            return 'owned';
        }

        return $this->access_level === BookAccessLevel::Vip && $user?->hasActiveVip() === true ? 'vip' : null;
    }

    public function isOwnedBy(?User $user): bool
    {
        // Catalog queries preload is_owned for the current reader (withOwnershipOf), so lists avoid N+1.
        if (array_key_exists('is_owned', $this->attributes)) {
            return (bool) $this->attributes['is_owned'];
        }

        return $user?->ownsBook($this) === true;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'access_level' => BookAccessLevel::class,
            'average_rating' => 'decimal:2',
            'price_vnd' => 'integer',
            'published_at' => 'datetime',
            'review_count' => 'integer',
            'translations' => 'array',
            'status' => BookStatus::class,
        ];
    }

    /**
     * @param  Builder<Book>  $query
     * @return Builder<Book>
     */
    #[Scope]
    protected function visibleToReaders(Builder $query): Builder
    {
        return $query->where('status', BookStatus::Published->value);
    }

    /**
     * @param  Builder<Book>  $query
     * @return Builder<Book>
     */
    #[Scope]
    protected function withContentAvailability(Builder $query): Builder
    {
        return $query->withExists([
            'files as has_epub' => fn (Builder $files): Builder => $files
                ->where('type', BookFileType::Epub->value)
                ->where('is_active', true),
            'files as has_audiobook' => fn (Builder $files): Builder => $files
                ->where('type', BookFileType::Audio->value)
                ->where('is_active', true),
        ]);
    }

    /**
     * @param  Builder<Book>  $query
     * @return Builder<Book>
     */
    #[Scope]
    protected function withOwnershipOf(Builder $query, ?User $user): Builder
    {
        return $query->withExists([
            'ownerships as is_owned' => fn (Builder $ownerships): Builder => $ownerships
                ->where('user_id', $user?->id)
                ->whereNull('revoked_at'),
        ]);
    }

    /**
     * @param  Builder<Book>  $query
     * @return Builder<Book>
     */
    #[Scope]
    protected function search(Builder $query, string $term): Builder
    {
        $term = trim($term);

        if ($term === '') {
            return $query;
        }

        $escapedTerm = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
        $pattern = "%{$escapedTerm}%";

        // shortcut: unaccent ILIKE scans text, add indexed search vectors when catalog query plans require them.
        return $query->where(function (Builder $query) use ($pattern): void {
            $query
                ->whereRaw("unaccent(books.title) ILIKE unaccent(?) ESCAPE '\\'", [$pattern])
                ->orWhereRaw("unaccent(books.original_title) ILIKE unaccent(?) ESCAPE '\\'", [$pattern])
                ->orWhereRaw("unaccent(books.synopsis) ILIKE unaccent(?) ESCAPE '\\'", [$pattern])
                ->orWhereHas('author', fn (Builder $authorQuery): Builder => $authorQuery->whereRaw(
                    "(unaccent(authors.name) ILIKE unaccent(?) ESCAPE '\\' OR unaccent(authors.original_name) ILIKE unaccent(?) ESCAPE '\\')",
                    [$pattern, $pattern],
                ))
                ->orWhereHas('genres', fn (Builder $genreQuery): Builder => $genreQuery->whereRaw(
                    "unaccent(genres.name) ILIKE unaccent(?) ESCAPE '\\'",
                    [$pattern],
                ))
                ->orWhereHas('alternativeTitles', fn (Builder $titleQuery): Builder => $titleQuery->whereRaw(
                    "unaccent(book_alternative_titles.title) ILIKE unaccent(?) ESCAPE '\\'",
                    [$pattern],
                ))
                ->orWhereHas('keywords', fn (Builder $keywordQuery): Builder => $keywordQuery->whereRaw(
                    "unaccent(book_keywords.value) ILIKE unaccent(?) ESCAPE '\\'",
                    [$pattern],
                ));
        });
    }
}
