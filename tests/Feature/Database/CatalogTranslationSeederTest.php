<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\Book;
use App\Models\Genre;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\CatalogTranslationSeeder;
use Database\Seeders\ImportedCatalogSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

final class CatalogTranslationSeederTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_every_demo_book_and_genre_has_chinese_korean_and_japanese_texts(): void
    {
        $this->seed([CatalogSeeder::class, ImportedCatalogSeeder::class, CatalogTranslationSeeder::class]);

        $this->assertSame(12, Book::query()->count());
        foreach (Book::query()->get() as $book) {
            foreach (['zh', 'ko', 'ja'] as $locale) {
                $this->assertNotEmpty($book->translations[$locale]['synopsis'] ?? null, "{$book->slug} has no {$locale} synopsis");
                $this->assertNotEmpty($book->translations[$locale]['original_language'] ?? null, "{$book->slug} has no {$locale} original_language");
            }
        }

        $this->assertSame(6, Genre::query()->count());
        foreach (Genre::query()->get() as $genre) {
            $this->assertEqualsCanonicalizing(['zh', 'ko', 'ja'], array_keys($genre->translations ?? []), "{$genre->slug} is missing a language");
        }
    }
}
