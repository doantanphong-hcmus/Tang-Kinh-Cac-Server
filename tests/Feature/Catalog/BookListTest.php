<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Models\Book;
use App\Models\BookFile;
use App\Models\BookOwnership;
use App\Models\Genre;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class BookListTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_requires_authentication(): void
    {
        $this->getJson('/api/v1/books')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }

    public function test_returns_only_published_books_in_title_order_with_pagination_metadata(): void
    {
        $beta = Book::factory()->published()->create(['title' => 'Beta']);
        $alpha = Book::factory()->published()->create(['title' => 'Alpha']);
        Book::factory()->create(['title' => 'Draft']);
        Book::factory()->archived()->create(['title' => 'Archived']);
        $this->authenticate();

        $response = $this->getJson('/api/v1/books');

        $response
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $alpha->id)
            ->assertJsonPath('data.0.author.name', $alpha->author->name)
            ->assertJsonPath('data.1.id', $beta->id)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.last_page', 1)
            ->assertJsonMissingPath('links');
    }

    public function test_reports_only_active_file_content(): void
    {
        $book = Book::factory()->published()->create();
        BookFile::factory()->for($book)->create();
        BookFile::factory()->audio()->inactive()->for($book)->create();
        $this->authenticate();

        $response = $this->getJson('/api/v1/books');

        $response
            ->assertOk()
            ->assertJsonPath('data.0.has_epub', true)
            ->assertJsonPath('data.0.has_audiobook', false)
            ->assertJsonMissingPath('data.0.storage_path')
            ->assertJsonMissingPath('data.0.storage_disk');
    }

    public function test_searches_titles_without_accents_or_case(): void
    {
        $matchingBook = Book::factory()->published()->create(['title' => 'Truyện Kiều']);
        Book::factory()->published()->create(['title' => 'Lục Vân Tiên']);
        $this->authenticate();

        $response = $this->getJson('/api/v1/books?q=TRUYEN%20KIEU');

        $response
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $matchingBook->id);
    }

    public function test_combines_genre_country_and_access_level_filters(): void
    {
        $genre = Genre::factory()->create(['slug' => 'classics']);
        $otherGenre = Genre::factory()->create(['slug' => 'history']);
        $matchingBook = Book::factory()->published()->vip()->create(['country' => 'Vietnam']);
        $matchingBook->genres()->attach($genre);
        $freeBook = Book::factory()->published()->create(['country' => 'Vietnam']);
        $freeBook->genres()->attach($genre);
        $foreignBook = Book::factory()->published()->vip()->create(['country' => 'France']);
        $foreignBook->genres()->attach($genre);
        $otherGenreBook = Book::factory()->published()->vip()->create(['country' => 'Vietnam']);
        $otherGenreBook->genres()->attach($otherGenre);
        $this->authenticate();

        $response = $this->getJson('/api/v1/books?genre=CLASSICS&country=vietnam&access_level=VIP');

        $response
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $matchingBook->id);
    }

    public function test_country_filter_treats_sql_wildcards_as_literal_text(): void
    {
        Book::factory()->published()->create(['country' => 'Vietnam']);
        Book::factory()->published()->create(['country' => 'France']);
        $this->authenticate();

        $response = $this->getJson('/api/v1/books?country=%25');

        $response
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    #[DataProvider('sortOrders')]
    public function test_sorts_books_deterministically(string $sort, array $expectedTitles): void
    {
        Book::factory()->published()->create([
            'title' => 'Alpha',
            'average_rating' => '4.50',
            'published_at' => '2026-01-01 00:00:00',
        ]);
        Book::factory()->published()->create([
            'title' => 'Beta',
            'average_rating' => '3.00',
            'published_at' => '2026-03-01 00:00:00',
        ]);
        Book::factory()->published()->create([
            'title' => 'Gamma',
            'average_rating' => '4.50',
            'published_at' => '2026-02-01 00:00:00',
        ]);
        Book::factory()->published()->create([
            'title' => 'Delta',
            'average_rating' => '0.00',
            'published_at' => null,
        ]);
        $this->authenticate();

        $response = $this->getJson("/api/v1/books?sort={$sort}");

        $response->assertOk();
        $this->assertSame($expectedTitles, $response->json('data.*.title'));
    }

    public function test_applies_requested_page_size_and_page(): void
    {
        Book::factory()->published()->create(['title' => 'Alpha']);
        Book::factory()->published()->create(['title' => 'Beta']);
        $gamma = Book::factory()->published()->create(['title' => 'Gamma']);
        $this->authenticate();

        $response = $this->getJson('/api/v1/books?per_page=2&page=2');

        $response
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $gamma->id)
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 2);
    }

    public function test_newest_pagination_uses_id_as_stable_tie_breaker(): void
    {
        $firstBook = Book::factory()->published()->create([
            'published_at' => '2026-01-01 00:00:00',
        ]);
        Book::factory()->published()->create([
            'published_at' => '2026-01-01 00:00:00',
        ]);
        $this->authenticate();

        $response = $this->getJson('/api/v1/books?sort=newest&per_page=1&page=2');

        $response
            ->assertOk()
            ->assertJsonPath('data.0.id', $firstBook->id);
    }

    public function test_full_catalog_page_has_bounded_queries_and_response_time(): void
    {
        Book::factory()->published()->count(50)->create();
        $this->authenticate();
        $this->expectsDatabaseQueryCount(3);

        $startedAt = hrtime(true);
        $response = $this->getJson('/api/v1/books?per_page=50');
        $elapsedMilliseconds = (hrtime(true) - $startedAt) / 1_000_000;

        $response
            ->assertOk()
            ->assertJsonCount(50, 'data')
            ->assertJsonPath('meta.per_page', 50);

        // This generous ceiling catches accidental unbounded work without pretending to be a load benchmark.
        $this->assertLessThan(2_000, $elapsedMilliseconds);
    }

    public function test_reports_price_ownership_and_access_for_the_reader_without_extra_queries(): void
    {
        $reader = User::factory()->vip()->create();
        $free = Book::factory()->published()->create(['title' => 'A Free']);
        $ownedPremium = Book::factory()->published()->premium(49000)->create(['title' => 'B Owned Premium']);
        $lockedPremium = Book::factory()->published()->premium(59000)->create(['title' => 'C Locked Premium']);
        $vipBook = Book::factory()->published()->vip()->create(['title' => 'D Vip', 'price_vnd' => 49000]);
        $revoked = Book::factory()->published()->premium(49000)->create(['title' => 'E Revoked']);
        BookOwnership::factory()->for($reader)->for($ownedPremium)->create();
        BookOwnership::factory()->for($reader)->for($revoked)->create(['revoked_at' => now()]);
        // Another reader's ownership must not leak into this reader's flags.
        BookOwnership::factory()->for($lockedPremium)->create();
        Sanctum::actingAs($reader);
        $this->expectsDatabaseQueryCount(3);

        $books = $this->getJson('/api/v1/books')->assertOk()->json('data');

        $flags = array_map(fn (array $book): array => array_intersect_key($book, array_flip([
            'id', 'price_vnd', 'vip_price_vnd', 'is_purchasable', 'is_owned', 'can_access', 'access_reason',
        ])), $books);
        $this->assertSame([
            ['id' => $free->id, 'price_vnd' => null, 'vip_price_vnd' => null, 'is_purchasable' => false, 'is_owned' => false, 'can_access' => true, 'access_reason' => 'free'],
            ['id' => $ownedPremium->id, 'price_vnd' => 49000, 'vip_price_vnd' => 44100, 'is_purchasable' => false, 'is_owned' => true, 'can_access' => true, 'access_reason' => 'owned'],
            ['id' => $lockedPremium->id, 'price_vnd' => 59000, 'vip_price_vnd' => 53100, 'is_purchasable' => true, 'is_owned' => false, 'can_access' => false, 'access_reason' => null],
            ['id' => $vipBook->id, 'price_vnd' => 49000, 'vip_price_vnd' => 44100, 'is_purchasable' => true, 'is_owned' => false, 'can_access' => true, 'access_reason' => 'vip'],
            ['id' => $revoked->id, 'price_vnd' => 49000, 'vip_price_vnd' => 44100, 'is_purchasable' => true, 'is_owned' => false, 'can_access' => false, 'access_reason' => null],
        ], $flags);
    }

    #[DataProvider('invalidFilters')]
    public function test_rejects_invalid_filter_values(string $query, string $field, string $message): void
    {
        $this->authenticate();

        $response = $this->getJson("/api/v1/books?{$query}");

        $response
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonPath("error.fields.{$field}.0", $message);
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function sortOrders(): array
    {
        return [
            'title' => ['title', ['Alpha', 'Beta', 'Delta', 'Gamma']],
            'newest with undated books last' => ['newest', ['Beta', 'Gamma', 'Alpha', 'Delta']],
            'rating with id tie breaker' => ['rating', ['Alpha', 'Gamma', 'Beta', 'Delta']],
        ];
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function invalidFilters(): array
    {
        return [
            'search must be a string' => ['q[]=term', 'q', 'The q field must be a string.'],
            'search above length limit' => [
                'q='.str_repeat('a', 201),
                'q',
                'The q field must not be greater than 200 characters.',
            ],
            'genre must be a string' => ['genre[]=classics', 'genre', 'The genre field must be a string.'],
            'genre above length limit' => [
                'genre='.str_repeat('a', 256),
                'genre',
                'The genre field must not be greater than 255 characters.',
            ],
            'country must be a string' => ['country[]=Vietnam', 'country', 'The country field must be a string.'],
            'country above length limit' => [
                'country='.str_repeat('a', 101),
                'country',
                'The country field must not be greater than 100 characters.',
            ],
            'page must be an integer' => ['page=second', 'page', 'The page field must be an integer.'],
            'page below one' => ['page=0', 'page', 'The page field must be at least 1.'],
            'page size must be an integer' => [
                'per_page=many',
                'per_page',
                'The per page field must be an integer.',
            ],
            'page size below limit' => ['per_page=0', 'per_page', 'The per page field must be between 1 and 50.'],
            'page size above limit' => ['per_page=51', 'per_page', 'The per page field must be between 1 and 50.'],
            'unknown access level' => ['access_level=gold', 'access_level', 'The selected access level is invalid.'],
            'untrusted sort value' => ['sort=title%20desc', 'sort', 'The selected sort is invalid.'],
        ];
    }

    private function authenticate(): void
    {
        Sanctum::actingAs(User::factory()->create());
    }
}
