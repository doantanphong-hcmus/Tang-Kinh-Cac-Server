<?php

declare(strict_types=1);

namespace App\Actions\Books;

use App\Exceptions\IsbnLookupFailed;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Runs the two Tavily web searches whose results are the only evidence Gemini may cite.
 * Search queries hold the ISBN, so they are never logged.
 */
final class SearchBookEvidence
{
    private const string ENDPOINT = 'https://api.tavily.com/search';

    private const int TIMEOUT_SECONDS = 10;

    /**
     * @return list<array{url: string, title: string, content: string}> HTTPS results only, one per URL.
     *
     * @throws IsbnLookupFailed
     */
    public function handle(string $normalizedIsbn): array
    {
        $isbnResults = $this->pagesShowingIsbn($normalizedIsbn, 'basic');

        // Basic search often misses Vietnamese editions that advanced search finds, so a miss gets one deeper try before not_found.
        if ($isbnResults === []) {
            $isbnResults = $this->pagesShowingIsbn($normalizedIsbn, 'advanced');
        }

        if ($isbnResults === []) {
            return [];
        }

        // shortcut: the review query reuses the first matching hit's title, which a shop may fill with keywords; switch to the title Gemini identifies if live checks show wrong-book reviews.
        $title = preg_split('/\s[:|\-–]\s|;|\s\(/u', $isbnResults[0]['title'])[0];
        $evidence = [];

        foreach ([...$isbnResults, ...$this->search("{$title} review đánh giá")] as $result) {
            if (str_starts_with($result['url'], 'https://')) {
                $evidence[$result['url']] ??= $result;
            }
        }

        return array_values($evidence);
    }

    /**
     * Tavily also returns generic ISBN tool pages and other books: only a hit that shows this ISBN is evidence.
     *
     * @return list<array{url: string, title: string, content: string}>
     *
     * @throws IsbnLookupFailed
     */
    private function pagesShowingIsbn(string $normalizedIsbn, string $depth): array
    {
        return array_values(array_filter(
            $this->search("\"{$normalizedIsbn}\"", $depth),
            fn (array $result): bool => str_contains(str_replace(['-', ' '], '', $result['url'].$result['title'].$result['content']), $normalizedIsbn),
        ));
    }

    /**
     * @return list<array{url: string, title: string, content: string}>
     *
     * @throws IsbnLookupFailed
     */
    private function search(string $query, string $depth = 'basic'): array
    {
        $key = config('services.tavily.key');

        if (! is_string($key) || $key === '') {
            throw IsbnLookupFailed::unavailable('search_missing_key');
        }

        try {
            $response = Http::withToken($key)
                ->timeout(self::TIMEOUT_SECONDS)
                ->post(self::ENDPOINT, ['query' => $query, 'search_depth' => $depth, 'max_results' => 8, 'country' => 'vietnam']);
        } catch (ConnectionException $exception) {
            throw str_contains($exception->getMessage(), 'cURL error 28')
                ? IsbnLookupFailed::timeout()
                : IsbnLookupFailed::unavailable('search_connection');
        }

        if ($response->failed()) {
            throw IsbnLookupFailed::unavailable(match ($response->status()) {
                401, 403 => 'search_auth',
                429, 432, 433 => 'search_quota',
                default => 'search_http',
            });
        }

        $results = $response->json('results');

        if (! is_array($results)) {
            throw IsbnLookupFailed::unavailable('search_bad_response');
        }

        $items = [];

        foreach ($results as $item) {
            if (is_array($item) && is_string($item['url'] ?? null)) {
                $items[] = [
                    'url' => $item['url'],
                    'title' => is_string($item['title'] ?? null) ? $item['title'] : '',
                    'content' => is_string($item['content'] ?? null) ? $item['content'] : '',
                ];
            }
        }

        return $items;
    }
}
