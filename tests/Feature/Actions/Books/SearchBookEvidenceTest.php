<?php

declare(strict_types=1);

namespace Tests\Feature\Actions\Books;

use App\Actions\Books\SearchBookEvidence;
use App\Exceptions\IsbnLookupFailed;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class SearchBookEvidenceTest extends TestCase
{
    private const string ISBN = '9786041018335';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['services.tavily.key' => 'tvly-test-key']);
    }

    public function test_keeps_isbn_hits_then_searches_reviews_of_the_first_hit_title_and_merges_https_results(): void
    {
        $libraryHit = ['url' => 'https://library.fpt.edu.vn/namiya', 'title' => 'Điều kỳ diệu của tiệm tạp hóa Namiya; Higashino Keigo/Phương Nam dịch', 'content' => 'ISBN 978-604-1-01833-5'];
        Http::fake(fn (Request $request) => Http::response(['results' => str_starts_with($request['query'], '"')
            ? [
                ['url' => 'https://isbn-tool.example.com/', 'title' => 'ISBN-Suche', 'content' => 'ISBN 9780306406157'],
                $libraryHit,
                ['url' => 'http://old-shop.vn/'.self::ISBN, 'title' => 'Namiya', 'content' => 'Shop'],
            ]
            : [
                ['url' => 'https://library.fpt.edu.vn/namiya', 'title' => 'Duplicate', 'content' => 'Again'],
                ['url' => 'https://www.goodreads.com/review/show/42', 'title' => 'Review', 'content' => 'Hay', 'score' => 0.9],
                ['title' => 'No url'],
            ]]));

        $evidence = (new SearchBookEvidence)->handle(self::ISBN);

        $this->assertSame([
            $libraryHit,
            ['url' => 'https://www.goodreads.com/review/show/42', 'title' => 'Review', 'content' => 'Hay'],
        ], $evidence);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request['query'] === '"'.self::ISBN.'"'
            && $request->hasHeader('Authorization', 'Bearer tvly-test-key')
            && $request['search_depth'] === 'basic'
            && $request['country'] === 'vietnam');
        Http::assertSent(fn (Request $request): bool => $request['query'] === 'Điều kỳ diệu của tiệm tạp hóa Namiya review đánh giá');
    }

    public function test_tries_an_advanced_search_then_skips_the_review_search_when_no_hit_shows_the_isbn(): void
    {
        Http::fake(['api.tavily.com/*' => Http::response(['results' => [
            ['url' => 'https://tr.wikipedia.org/wiki/Kitap_kaynakları', 'title' => 'Kitap kaynakları - Vikipedi', 'content' => 'ISBN 978-0-674-36445-5'],
        ]])]);

        $this->assertSame([], (new SearchBookEvidence)->handle(self::ISBN));
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request['query'] === '"'.self::ISBN.'"' && $request['search_depth'] === 'advanced');
    }

    public function test_a_basic_search_miss_is_found_by_the_advanced_search(): void
    {
        $libraryHit = ['url' => 'https://library.fpt.edu.vn/namiya', 'title' => 'Namiya', 'content' => 'ISBN '.self::ISBN];
        Http::fake(fn (Request $request) => Http::response(['results' => match (true) {
            $request['search_depth'] === 'advanced' => [$libraryHit],
            str_starts_with($request['query'], '"') => [['url' => 'https://other-shop.example.com/', 'title' => 'Libro', 'content' => 'ISBN 9780306406157']],
            default => [],
        }]));

        $this->assertSame([$libraryHit], (new SearchBookEvidence)->handle(self::ISBN));
        Http::assertSentCount(3);
    }

    public function test_a_timeout_is_a_lookup_timeout(): void
    {
        Http::fake(['api.tavily.com/*' => Http::failedConnection('cURL error 28: Operation timed out after 10001 milliseconds')]);

        $failure = $this->failure();

        $this->assertSame(504, $failure->status);
    }

    /**
     * @return array<string, array{\Closure(): void, string}>
     */
    public static function unavailableCases(): array
    {
        return [
            'connection failure' => [fn () => Http::fake(['api.tavily.com/*' => Http::failedConnection()]), 'search_connection'],
            'bad key' => [fn () => Http::fake(['api.tavily.com/*' => Http::response([], 401)]), 'search_auth'],
            'rate limited' => [fn () => Http::fake(['api.tavily.com/*' => Http::response([], 429)]), 'search_quota'],
            'plan limit' => [fn () => Http::fake(['api.tavily.com/*' => Http::response([], 432)]), 'search_quota'],
            'server error' => [fn () => Http::fake(['api.tavily.com/*' => Http::response([], 500)]), 'search_http'],
            'body without results' => [fn () => Http::fake(['api.tavily.com/*' => Http::response('oops')]), 'search_bad_response'],
            'missing key' => [fn () => config(['services.tavily.key' => null]), 'search_missing_key'],
        ];
    }

    /**
     * @param  \Closure(): void  $arrange
     */
    #[DataProvider('unavailableCases')]
    public function test_provider_failures_are_unavailable_never_an_empty_result(\Closure $arrange, string $reason): void
    {
        $arrange();

        $failure = $this->failure();

        $this->assertSame(503, $failure->status);
        $this->assertSame($reason, $failure->reason);
    }

    private function failure(): IsbnLookupFailed
    {
        try {
            (new SearchBookEvidence)->handle(self::ISBN);
        } catch (IsbnLookupFailed $failure) {
            return $failure;
        }

        $this->fail('The search did not fail.');
    }
}
