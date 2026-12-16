<?php

declare(strict_types=1);

namespace Tests\Feature\Books;

use App\Models\User;
use Closure;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Plan §7 acceptance checks through the endpoint. The rest are proven one level down:
 * 8, 9 and every Gemini failure in LookupBookByIsbnTest; every Tavily failure in SearchBookEvidenceTest;
 * 10–13, 17 and 18 in ValidateIsbnLookupResultTest.
 */
final class IsbnLookupTest extends TestCase
{
    private const string EVIDENCE_URL = 'https://nhanam.vn/sach/namiya';

    /** One search hit that shows the test ISBN, so the lookup goes on to Gemini. */
    private const array EVIDENCE = [['url' => self::EVIDENCE_URL, 'title' => 'Namiya - Nhã Nam', 'content' => 'ISBN 9780306406157']];

    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['services.tavily.key' => 'tvly-test-key', 'services.gemini.key' => 'gemini-test-key']);
    }

    public function test_requires_authentication(): void
    {
        $this->postJson('/api/v1/books/isbn-lookup', ['isbn' => '9780306406157'])
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }

    public function test_rejects_invalid_isbns_without_calling_gemini(): void
    {
        Sanctum::actingAs(User::factory()->create());

        foreach ([null, '', ['9780306406157'], '9780306406158', '030640615X', '97803064061', '9771234567003', '0-306-40615-2a'] as $isbn) {
            $this->postJson('/api/v1/books/isbn-lookup', ['isbn' => $isbn])
                ->assertUnprocessable()
                ->assertJsonPath('error.code', 'ISBN_INVALID')
                ->assertHeader('X-Request-ID');
        }

        Http::assertNothingSent();
    }

    public function test_accepts_spaced_hyphenated_and_lowercase_x_isbns(): void
    {
        Sanctum::actingAs(User::factory()->create());
        // A failing search ends each lookup early; the point here is the ISBN the provider receives.
        Http::fake(['api.tavily.com/*' => Http::response([], 500)]);

        foreach (['978-0-306-40615-7' => '9780306406157', ' 978 0306 406157 ' => '9780306406157', '0-306-40615-2' => '0306406152', '0-8044-2957-x' => '080442957X'] as $isbn => $normalized) {
            $this->postJson('/api/v1/books/isbn-lookup', ['isbn' => $isbn])
                ->assertStatus(503)
                ->assertJsonPath('error.code', 'ISBN_LOOKUP_UNAVAILABLE');

            Http::assertSent(fn (Request $request): bool => $request['query'] === "\"{$normalized}\"");
        }
    }

    public function test_sixth_accepted_lookup_in_a_minute_is_limited_and_invalid_isbns_do_not_count(): void
    {
        $reader = User::factory()->create();
        Sanctum::actingAs($reader);
        Http::fake(['api.tavily.com/*' => Http::response([], 500)]);

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->postJson('/api/v1/books/isbn-lookup', ['isbn' => 'not-an-isbn'])->assertUnprocessable();
        }

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/v1/books/isbn-lookup', ['isbn' => '9780306406157'])->assertStatus(503);
        }

        $this->postJson('/api/v1/books/isbn-lookup', ['isbn' => '9780306406157'])
            ->assertTooManyRequests()
            ->assertJsonPath('error.code', 'TOO_MANY_REQUESTS')
            ->assertHeader('Retry-After');

        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/v1/books/isbn-lookup', ['isbn' => '9780306406157'])->assertStatus(503);

        $this->travel(61)->seconds();
        Sanctum::actingAs($reader);
        $this->postJson('/api/v1/books/isbn-lookup', ['isbn' => '9780306406157'])->assertStatus(503);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function acceptedIsbns(): array
    {
        return [
            'ISBN-13 with hyphens' => ['978-0-306-40615-7', '9780306406157'],
            'ISBN-10 ending in a lowercase x' => ['0-8044-2957-x', '080442957X'],
        ];
    }

    #[DataProvider('acceptedIsbns')]
    public function test_returns_a_cited_found_result_for_the_normalized_isbn(string $isbn, string $normalized): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->fakeProviders([['url' => self::EVIDENCE_URL, 'title' => 'Namiya - Nhã Nam', 'content' => "ISBN {$normalized}"]], self::found($normalized));

        $this->postJson('/api/v1/books/isbn-lookup', ['isbn' => $isbn])
            ->assertOk()
            ->assertExactJson(['data' => self::found($normalized) + ['grounding' => ['search_suggestions_html' => null]]]);
    }

    public function test_an_isbn_the_search_cannot_find_is_a_not_found_without_asking_gemini(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->fakeProviders([], self::notFound());

        $this->postJson('/api/v1/books/isbn-lookup', ['isbn' => '9780306406157'])
            ->assertOk()
            ->assertExactJson(['data' => self::notFound() + ['grounding' => ['search_suggestions_html' => null]]]);

        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'generativelanguage.googleapis.com'));
    }

    public function test_a_not_found_that_breaks_the_rules_is_an_invalid_response_not_a_result(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $notFound = self::notFound();
        $notFound['praise'] = [['text' => 'Hay.', 'basis' => 'ai_inference', 'scope' => 'work', 'source_ids' => ['x'], 'original_language' => 'vi', 'translated' => false]];
        $this->fakeProviders(self::EVIDENCE, $notFound);

        $this->postJson('/api/v1/books/isbn-lookup', ['isbn' => '9780306406157'])
            ->assertStatus(502)
            ->assertJsonPath('error.code', 'ISBN_LOOKUP_INVALID_RESPONSE');
    }

    /**
     * @return array<string, array{Closure(): void, int, string}>
     */
    public static function providerFailures(): array
    {
        return [
            'search timeout' => [fn () => Http::fake(['api.tavily.com/*' => Http::failedConnection('cURL error 28: Operation timed out')]), 504, 'ISBN_LOOKUP_TIMEOUT'],
            'search quota used up' => [fn () => Http::fake(['api.tavily.com/*' => Http::response(['detail' => 'provider secret detail'], 432)]), 503, 'ISBN_LOOKUP_UNAVAILABLE'],
            'Gemini rate limit' => [fn () => self::fakeProviders(self::EVIDENCE, Http::response(['error' => ['message' => 'provider secret detail']], 429)), 503, 'ISBN_LOOKUP_UNAVAILABLE'],
            'Gemini bad JSON' => [fn () => self::fakeProviders(self::EVIDENCE, '{"status": "provider secret detail'), 502, 'ISBN_LOOKUP_INVALID_RESPONSE'],
        ];
    }

    /**
     * @param  Closure(): void  $arrange
     */
    #[DataProvider('providerFailures')]
    public function test_provider_failures_are_generic_errors_that_leak_nothing_and_log_nothing(Closure $arrange, int $status, string $code): void
    {
        Exceptions::fake();
        Sanctum::actingAs(User::factory()->create());
        $arrange();

        $response = $this->postJson('/api/v1/books/isbn-lookup', ['isbn' => '978-0-306-40615-7'])
            ->assertStatus($status)
            ->assertJsonPath('error.code', $code)
            ->assertHeader('X-Request-ID');

        foreach (['9780306406157', 'tvly-test-key', 'gemini-test-key', 'provider secret detail', 'ISBN:'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $response->getContent());
        }

        Exceptions::assertNothingReported();
    }

    /**
     * @param  list<array{url: string, title: string, content: string}>  $searchResults
     * @param  array<string, mixed>|string|mixed  $gemini  A LookupResult, the raw answer text, or a faked response.
     */
    private static function fakeProviders(array $searchResults, mixed $gemini): void
    {
        if (is_array($gemini) || is_string($gemini)) {
            $text = is_string($gemini) ? $gemini : json_encode($gemini, JSON_UNESCAPED_UNICODE);
            $gemini = Http::response(['candidates' => [['content' => ['parts' => [['text' => $text]]], 'finishReason' => 'STOP']]]);
        }

        Http::fake([
            'api.tavily.com/*' => Http::response(['results' => $searchResults]),
            'generativelanguage.googleapis.com/*' => $gemini,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function found(string $isbn): array
    {
        return [
            'status' => 'found',
            'input_isbn' => $isbn,
            'language' => 'vi',
            'book' => [
                'title' => 'Điều kỳ diệu của tiệm tạp hóa Namiya',
                'authors' => ['Higashino Keigo'],
                'publisher' => 'Nhã Nam',
                'publication_year' => 2018,
                'edition' => null,
                'source_ids' => ['meta_1'],
            ],
            'introduction' => [
                'text' => 'Một tiệm tạp hóa cũ nhận những lá thư xin lời khuyên.',
                'basis' => 'source_summary',
                'scope' => 'work',
                'source_ids' => ['meta_1'],
                'original_language' => 'vi',
                'translated' => false,
            ],
            'reviews' => [],
            'praise' => [],
            'criticism' => [],
            'edition_notes' => [],
            'review_coverage' => 'none',
            'limitations' => ['Chưa tìm thấy review công khai cho sách này.'],
            'sources' => [[
                'id' => 'meta_1',
                'site_name' => 'Nhã Nam',
                'kind' => 'publisher_description',
                'title' => 'Trang Nhã Nam',
                'url' => self::EVIDENCE_URL,
                'author' => null,
                'language' => 'vi',
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function notFound(): array
    {
        return [
            'status' => 'not_found',
            'input_isbn' => '9780306406157',
            'language' => 'vi',
            'book' => null,
            'introduction' => null,
            'reviews' => [],
            'praise' => [],
            'criticism' => [],
            'edition_notes' => [],
            'review_coverage' => 'not_applicable',
            'limitations' => ['Chưa đủ bằng chứng công khai để xác định sách theo ISBN này.'],
            'sources' => [],
        ];
    }
}
