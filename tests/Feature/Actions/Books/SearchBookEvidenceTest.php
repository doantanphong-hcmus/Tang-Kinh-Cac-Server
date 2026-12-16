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

    public function test_searches_the_isbn_then_reviews_of_the_first_hit_title_and_merges_https_results(): void
    {
        Http::fake(fn (Request $request) => Http::response(['results' => str_starts_with($request['query'], 'ISBN')
            ? [
                ['url' => 'https://nhanam.vn/namiya', 'title' => 'Điều kỳ diệu của tiệm tạp hóa Namiya - Nhã Nam', 'content' => 'Sách'],
                ['url' => 'http://old-shop.vn/namiya', 'title' => 'Namiya', 'content' => 'Shop'],
            ]
            : [
                ['url' => 'https://nhanam.vn/namiya', 'title' => 'Duplicate', 'content' => 'Again'],
                ['url' => 'https://www.goodreads.com/review/show/42', 'title' => 'Review', 'content' => 'Hay', 'score' => 0.9],
                ['title' => 'No url'],
            ]]));

        $evidence = (new SearchBookEvidence)->handle(self::ISBN);

        $this->assertSame([
            ['url' => 'https://nhanam.vn/namiya', 'title' => 'Điều kỳ diệu của tiệm tạp hóa Namiya - Nhã Nam', 'content' => 'Sách'],
            ['url' => 'https://www.goodreads.com/review/show/42', 'title' => 'Review', 'content' => 'Hay'],
        ], $evidence);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request['query'] === 'ISBN '.self::ISBN
            && $request->hasHeader('Authorization', 'Bearer tvly-test-key')
            && $request['search_depth'] === 'basic');
        Http::assertSent(fn (Request $request): bool => $request['query'] === 'Điều kỳ diệu của tiệm tạp hóa Namiya review đánh giá');
    }

    public function test_skips_the_review_search_when_the_isbn_search_finds_nothing(): void
    {
        Http::fake(['api.tavily.com/*' => Http::response(['results' => []])]);

        $this->assertSame([], (new SearchBookEvidence)->handle(self::ISBN));
        Http::assertSentCount(1);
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
