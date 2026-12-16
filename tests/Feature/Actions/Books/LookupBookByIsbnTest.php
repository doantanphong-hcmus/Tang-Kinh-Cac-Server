<?php

declare(strict_types=1);

namespace Tests\Feature\Actions\Books;

use App\Actions\Books\LookupBookByIsbn;
use App\Exceptions\IsbnLookupFailed;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class LookupBookByIsbnTest extends TestCase
{
    private const string ISBN = '9780306406157';

    private const string EVIDENCE_URL = 'https://nhanam.vn/sach/namiya';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['services.tavily.key' => 'tvly-test-key', 'services.gemini.key' => 'gemini-test-key', 'services.gemini.model' => 'gemini-test-model']);
    }

    public function test_returns_the_validated_answer_with_a_null_search_suggestion(): void
    {
        $this->fakeProviders(self::answer(self::found()));

        $result = $this->app->make(LookupBookByIsbn::class)->handle(self::ISBN);

        $this->assertSame(self::found() + ['grounding' => ['search_suggestions_html' => null]], $result);
        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), 'generativelanguage.googleapis.com')) {
                return false;
            }

            $prompt = $request['contents'][0]['parts'][0]['text'];

            return $request->url() === 'https://generativelanguage.googleapis.com/v1beta/models/gemini-test-model:generateContent'
                && $request->hasHeader('x-goog-api-key', 'gemini-test-key')
                && ! isset($request['tools'])
                && $request['generationConfig']['responseMimeType'] === 'application/json'
                && ! isset($request['generationConfig']['responseJsonSchema']['properties']['grounding'])
                && ! in_array('grounding', $request['generationConfig']['responseJsonSchema']['required'], true)
                && str_contains($prompt, 'ISBN: '.self::ISBN)
                && str_contains($prompt, '"url":"'.self::EVIDENCE_URL.'"')
                && ! str_contains($prompt, '{evidence_json}');
        });
    }

    public function test_a_citation_that_is_not_in_the_search_evidence_is_rejected(): void
    {
        $found = self::found();
        $found['sources'][0]['url'] = 'https://invented.example.com/namiya';
        $this->fakeProviders(self::answer($found));

        $this->assertSame(502, $this->failure()->status);
    }

    /**
     * @return array<string, array{Closure(): mixed, int, string}>
     */
    public static function geminiFailures(): array
    {
        return [
            'timeout' => [fn () => Http::failedConnection('cURL error 28: Operation timed out'), 504, 'timeout'],
            'connection failure' => [fn () => Http::failedConnection(), 503, 'connection'],
            'quota' => [fn () => Http::response([], 429), 503, 'quota'],
            'server error' => [fn () => Http::response([], 500), 503, 'provider_http'],
            'blocked prompt' => [fn () => Http::response(['promptFeedback' => ['blockReason' => 'SAFETY']]), 503, 'blocked'],
            'safety stop' => [fn () => self::answer(self::found(), 'SAFETY'), 503, 'blocked'],
            'cut off' => [fn () => self::answer(self::found(), 'MAX_TOKENS'), 502, 'max_tokens'],
            'no text' => [fn () => self::answer(''), 502, 'no_text'],
            'bad json' => [fn () => self::answer('{"status": "found"'), 502, 'bad_json'],
            'unknown key' => [fn () => self::answer(self::found() + ['rating' => 5]), 502, 'shape'],
        ];
    }

    /**
     * @param  Closure(): mixed  $gemini
     */
    #[DataProvider('geminiFailures')]
    public function test_gemini_failures_never_become_a_result(Closure $gemini, int $status, string $reason): void
    {
        $this->fakeProviders($gemini());

        $failure = $this->failure();

        $this->assertSame($status, $failure->status);

        if ($reason !== 'shape') {
            $this->assertSame($reason, $failure->reason);
        }
    }

    public function test_a_missing_gemini_key_is_unavailable_and_gemini_is_not_called(): void
    {
        config(['services.gemini.key' => '']);
        $this->fakeProviders(self::answer(self::found()));

        $failure = $this->failure();

        $this->assertSame(503, $failure->status);
        $this->assertSame('missing_key', $failure->reason);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'generativelanguage.googleapis.com'));
    }

    private function fakeProviders(mixed $gemini): void
    {
        Http::fake([
            'api.tavily.com/*' => Http::response(['results' => [
                ['url' => self::EVIDENCE_URL, 'title' => 'Namiya - Nhã Nam', 'content' => 'ISBN '.self::ISBN],
            ]]),
            'generativelanguage.googleapis.com/*' => $gemini,
        ]);
    }

    private function failure(): IsbnLookupFailed
    {
        try {
            $this->app->make(LookupBookByIsbn::class)->handle(self::ISBN);
        } catch (IsbnLookupFailed $failure) {
            return $failure;
        }

        $this->fail('The lookup did not fail.');
    }

    /**
     * @param  array<string, mixed>|string  $result
     */
    private static function answer(array|string $result, string $finishReason = 'STOP'): mixed
    {
        $text = is_string($result) ? $result : json_encode($result, JSON_UNESCAPED_UNICODE);

        return Http::response(['candidates' => [['content' => ['parts' => [['text' => $text]]], 'finishReason' => $finishReason]]]);
    }

    /**
     * A found book with publisher metadata only: coverage none, as the spec allows.
     *
     * @return array<string, mixed>
     */
    private static function found(): array
    {
        return [
            'status' => 'found',
            'input_isbn' => self::ISBN,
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
}
