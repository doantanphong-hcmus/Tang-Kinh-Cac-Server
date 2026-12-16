<?php

declare(strict_types=1);

namespace App\Actions\Books;

use App\Exceptions\IsbnLookupFailed;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use JsonException;

/**
 * Looks a book up by ISBN: Tavily search evidence, then one Gemini call with structured output, then validation.
 * Nothing is retried and nothing is logged; every failure is an IsbnLookupFailed, never a fake not_found.
 */
final class LookupBookByIsbn
{
    private const string GEMINI_BASE_URL = 'https://generativelanguage.googleapis.com/v1beta/models/';

    private const int GEMINI_TIMEOUT_SECONDS = 45;

    private const int DEADLINE_SECONDS = 55;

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
