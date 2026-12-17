<?php

declare(strict_types=1);

namespace App\Actions\Books;

use App\Exceptions\IsbnLookupFailed;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use JsonException;

/**
 * Looks a book up by ISBN: Tavily search evidence, then a Gemini call with structured output, then validation.
 * The last 10 found books are kept (least recently used dropped first), so a repeat scan gives the same answer; it still waits 17–23 s, like a real lookup.
 * Only a Gemini overload (503) is retried and nothing is logged; every failure is an IsbnLookupFailed, never a fake not_found.
 */
final class LookupBookByIsbn
{
    private const string GEMINI_BASE_URL = 'https://generativelanguage.googleapis.com/v1beta/models/';

    private const int GEMINI_TIMEOUT_SECONDS = 45;

    private const int DEADLINE_SECONDS = 55;

    private const int GEMINI_ATTEMPTS = 3;

    private const int OVERLOAD_PAUSE_MILLISECONDS = 1000;

    private const string RECENT_RESULTS_KEY = 'isbn-lookup:recent-results';

    private const int RECENT_RESULTS_LIMIT = 10;

    public function __construct(
        private readonly SearchBookEvidence $searchBookEvidence,
        private readonly ValidateIsbnLookupResult $validateIsbnLookupResult,
    ) {}

    /**
     * @return array<string, mixed> A LookupResult (schema v4), `grounding` included.
     *
     * @throws IsbnLookupFailed
     */
    public function handle(string $normalizedIsbn): array
    {
        /** @var array<string, mixed>|null $result */
        $result = Cache::get(self::RECENT_RESULTS_KEY, [])[$normalizedIsbn] ?? null;

        if ($result !== null) {
            // Demo choice: a remembered book waits as long as a real lookup (16–23 s live), so a repeat scan looks the same.
            Sleep::for(random_int(17, 23))->seconds();
        }

        $result ??= $this->lookUp($normalizedIsbn);

        // Only found books are kept: a not_found may be a one-off search miss that must not stick.
        if ($result['status'] === 'found') {
            $this->remember($normalizedIsbn, $result);
        }

        return $result;
    }

    /**
     * Moves the book to the newest end of the recent results, dropping the least recently used past the limit.
     *
     * @param  array<string, mixed>  $result
     */
    private function remember(string $normalizedIsbn, array $result): void
    {
        try {
            // The lock makes read-change-write one step, so two lookups finishing together cannot drop each other's book.
            Cache::lock(self::RECENT_RESULTS_KEY.':lock', 10)->block(5, function () use ($normalizedIsbn, $result): void {
                /** @var array<string, array<string, mixed>> $recentResults Oldest first. */
                $recentResults = Cache::get(self::RECENT_RESULTS_KEY, []);
                unset($recentResults[$normalizedIsbn]);
                $recentResults[$normalizedIsbn] = $result;

                Cache::put(self::RECENT_RESULTS_KEY, array_slice($recentResults, -self::RECENT_RESULTS_LIMIT, preserve_keys: true), now()->addDays(30));
            });
        } catch (LockTimeoutException) {
            // A missed cache write only costs the next scan a full lookup; the reader still gets this answer.
        }
    }

    /**
     * @return array<string, mixed>
     *
     * @throws IsbnLookupFailed
     */
    private function lookUp(string $normalizedIsbn): array
    {
        $deadline = microtime(true) + self::DEADLINE_SECONDS;
        $evidence = $this->searchBookEvidence->handle($normalizedIsbn);

        // No page shows this ISBN, so Gemini has nothing to cite; asking it anyway only burns quota and 45 s.
        if ($evidence === []) {
            return [
                'status' => 'not_found',
                'input_isbn' => $normalizedIsbn,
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
                'grounding' => ['search_suggestions_html' => null],
            ];
        }

        $text = $this->askGemini($this->prompt($normalizedIsbn, $evidence), $deadline);

        try {
            $decoded = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw IsbnLookupFailed::invalidResponse('bad_json');
        }

        $result = $this->validateIsbnLookupResult->handle($decoded, $normalizedIsbn, array_column($evidence, 'url'));

        // Tavily has no Google Search Suggestions to show (plan D4).
        return $result + ['grounding' => ['search_suggestions_html' => null]];
    }

    /**
     * @param  list<array{url: string, title: string, content: string}>  $evidence
     */
    private function prompt(string $normalizedIsbn, array $evidence): string
    {
        // strtr replaces in one pass, so placeholder-like text inside the evidence is never expanded.
        return strtr((string) file_get_contents(resource_path('isbn-lookup/prompt.txt')), [
            '{normalized_isbn}' => $normalizedIsbn,
            '{evidence_json}' => json_encode($evidence, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
        ]);
    }

    /**
     * @return string The answer text: the JSON Gemini wrote, not yet decoded.
     *
     * @throws IsbnLookupFailed
     */
    private function askGemini(string $prompt, float $deadline): string
    {
        $key = config('services.gemini.key');

        if (! is_string($key) || $key === '') {
            throw IsbnLookupFailed::unavailable('missing_key');
        }

        $attempt = 0;

        // An overloaded Gemini answers 503 within seconds, so a retry still fits the deadline; each try gets only the time left.
        do {
            if ($attempt > 0) {
                Sleep::for(self::OVERLOAD_PAUSE_MILLISECONDS)->milliseconds();
            }

            $timeout = min(self::GEMINI_TIMEOUT_SECONDS, $deadline - microtime(true));

            // Guzzle reads a zero timeout as "no timeout", so a spent deadline must stop here.
            if ($timeout <= 0) {
                throw IsbnLookupFailed::timeout();
            }

            try {
                $response = Http::withHeaders(['x-goog-api-key' => $key])
                    ->timeout($timeout)
                    ->post(self::GEMINI_BASE_URL.config('services.gemini.model').':generateContent', [
                        'contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
                        'generationConfig' => ['responseMimeType' => 'application/json', 'responseJsonSchema' => $this->schema()],
                    ]);
            } catch (ConnectionException $exception) {
                throw str_contains($exception->getMessage(), 'cURL error 28')
                    ? IsbnLookupFailed::timeout()
                    : IsbnLookupFailed::unavailable('connection');
            }
        } while ($response->status() === 503 && ++$attempt < self::GEMINI_ATTEMPTS);

        if ($response->failed()) {
            throw IsbnLookupFailed::unavailable($response->status() === 429 ? 'quota' : 'provider_http');
        }

        if ($response->json('promptFeedback.blockReason') !== null) {
            throw IsbnLookupFailed::unavailable('blocked');
        }

        $finishReason = $response->json('candidates.0.finishReason');

        if ($finishReason === 'MAX_TOKENS') {
            throw IsbnLookupFailed::invalidResponse('max_tokens');
        }

        if ($finishReason !== 'STOP') {
            // SAFETY and the other block reasons: the provider refused, the answer is not wrong.
            throw IsbnLookupFailed::unavailable('blocked');
        }

        $text = '';

        foreach ((array) $response->json('candidates.0.content.parts') as $part) {
            if (is_array($part) && is_string($part['text'] ?? null) && ! ($part['thought'] ?? false)) {
                $text .= $part['text'];
            }
        }

        if (trim($text) === '') {
            throw IsbnLookupFailed::invalidResponse('no_text');
        }

        return $text;
    }

    /**
     * Schema v4 without `grounding`, which the server adds itself.
     *
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        $schema = json_decode((string) file_get_contents(resource_path('isbn-lookup/schema.json')), true, flags: JSON_THROW_ON_ERROR);

        unset($schema['properties']['grounding']);
        $schema['required'] = array_values(array_diff($schema['required'], ['grounding']));

        return $schema;
    }
}
