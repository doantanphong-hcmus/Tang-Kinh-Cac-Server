<?php

declare(strict_types=1);

namespace App\Actions\Books;

use App\Exceptions\IsbnLookupFailed;

/**
 * Checks Gemini's answer against LookupResult schema v4 (without `grounding`) and the spec's rules.
 * Gemini does not enforce minLength, maxItems or uniqueItems, so every rule is checked here.
 * Any violation rejects the whole result: nothing is filtered or repaired.
 */
final class ValidateIsbnLookupResult
{
    private const array REVIEW_SOURCE_KINDS = ['editorial_review', 'reader_review'];

    /**
     * @param  list<string>  $groundedUrls  The URLs of the search evidence Gemini was given.
     * @return array<string, mixed>
     *
     * @throws IsbnLookupFailed
     */
    public function handle(mixed $result, string $normalizedIsbn, array $groundedUrls): array
    {
        $result = $this->object($result, [
            'status', 'input_isbn', 'language', 'book', 'introduction', 'reviews', 'praise',
            'criticism', 'edition_notes', 'review_coverage', 'limitations', 'sources',
        ]);

        $this->check(
            in_array($result['status'], ['found', 'not_found'], true)
                && $result['language'] === 'vi'
                && in_array($result['review_coverage'], ['available', 'limited', 'none', 'not_applicable'], true)
                && array_all($this->list($result['limitations']), $this->isText(...)),
            'shape',
        );
        $this->check($result['input_isbn'] === $normalizedIsbn, 'isbn_mismatch');

        $sourceKinds = $this->sources($result['sources'], $groundedUrls);

        if ($result['book'] !== null) {
            $book = $this->object($result['book'], ['title', 'authors', 'publisher', 'publication_year', 'edition', 'source_ids']);
            $this->check(
                $this->isText($book['title'])
                    && array_all($this->list($book['authors']), $this->isText(...))
                    && $this->isNullableString($book['publisher'])
                    && ($book['publication_year'] === null || is_int($book['publication_year']))
                    && $this->isNullableString($book['edition']),
                'shape',
            );
            $this->sourceIds($book['source_ids'], $sourceKinds);
        }

        if ($result['introduction'] !== null) {
            $this->statement($result['introduction'], $sourceKinds);
        }

        foreach ($this->list($result['reviews'], 4) as $review) {
            $this->review($review, $sourceKinds);
        }

        foreach (['praise', 'criticism'] as $section) {
            foreach ($this->list($result[$section], 3) as $statement) {
                $this->statement($statement, $sourceKinds, reviewSourcesOnly: true);
            }
        }

        foreach ($this->list($result['edition_notes'], 3) as $note) {
            $this->check($this->statement($note, $sourceKinds)['scope'] === 'edition', 'statement_rules');
        }

        $this->checkStatusAndCoverage($result);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function checkStatusAndCoverage(array $result): void
    {
        $coverage = $result['review_coverage'];
        $hasReviewContent = $result['reviews'] !== [] || $result['praise'] !== [] || $result['criticism'] !== [];
        $hasLimitation = $result['limitations'] !== [];

        if ($result['status'] === 'not_found') {
            $this->check(
                $result['book'] === null && $result['introduction'] === null && ! $hasReviewContent
                    && $result['edition_notes'] === [] && $result['sources'] === []
                    && $coverage === 'not_applicable' && $hasLimitation,
                'not_found_rules',
            );

            return;
        }

        $this->check($result['book'] !== null && $coverage !== 'not_applicable', 'found_rules');
        // A found book with publisher metadata only is a valid "none", never a not_found.
        $this->check($coverage !== 'none' || (! $hasReviewContent && $hasLimitation), 'coverage_rules');
        $this->check($coverage !== 'limited' || $hasLimitation, 'coverage_rules');
    }

    /**
     * @param  list<string>  $groundedUrls
     * @return array<string, string> Source kind by source id.
     */
    private function sources(mixed $sources, array $groundedUrls): array
    {
        $grounded = array_map(self::normalizeUrl(...), $groundedUrls);
        $kinds = [];

        foreach ($this->list($sources) as $source) {
            $source = $this->object($source, ['id', 'site_name', 'kind', 'title', 'url', 'author', 'language']);
            $this->check(
                $this->isText($source['id']) && $this->isText($source['site_name']) && $this->isText($source['title'])
                    && in_array($source['kind'], ['editorial_review', 'reader_review', 'publisher_description', 'book_metadata'], true)
                    && is_string($source['url'])
                    && $this->isNullableString($source['author']) && $this->isNullableString($source['language']),
                'shape',
            );
            $this->check(! array_key_exists($source['id'], $kinds), 'source_reference');
            $this->check(self::isSafeUrl($source['url']), 'unsafe_url');
            // No site allowlist: any public site counts, as long as the search really returned it.
            $this->check(in_array(self::normalizeUrl($source['url']), $grounded, true), 'citation_mismatch');

            $kinds[$source['id']] = $source['kind'];
        }

        return $kinds;
    }

    /**
     * @param  array<string, string>  $sourceKinds
     */
    private function review(mixed $review, array $sourceKinds): void
    {
        $review = $this->object($review, ['text', 'content_type', 'scope', 'source_id', 'original_language']);
        $this->check(
            $this->isText($review['text'])
                && in_array($review['content_type'], ['verbatim', 'abridged', 'translated', 'translated_abridged'], true)
                && in_array($review['scope'], ['work', 'edition'], true)
                && $this->isText($review['source_id']) && $this->isText($review['original_language']),
            'shape',
        );
        $this->resolve($review['source_id'], $sourceKinds, reviewSourcesOnly: true);

        // verbatim and abridged are Vietnamese originals; the translated labels need a foreign original.
        $isTranslated = in_array($review['content_type'], ['translated', 'translated_abridged'], true);
        $this->check($isTranslated !== self::isVietnamese($review['original_language']), 'language_label');
    }

    /**
     * @param  array<string, string>  $sourceKinds
     * @return array<string, mixed>
     */
    private function statement(mixed $statement, array $sourceKinds, bool $reviewSourcesOnly = false): array
    {
        $statement = $this->object($statement, ['text', 'basis', 'scope', 'source_ids', 'original_language', 'translated']);
        $this->check(
            $this->isText($statement['text'])
                && in_array($statement['basis'], ['source_summary', 'ai_inference'], true)
                && in_array($statement['scope'], ['work', 'edition'], true)
                && $this->isNullableString($statement['original_language'])
                && is_bool($statement['translated']),
            'shape',
        );
        $this->sourceIds($statement['source_ids'], $sourceKinds, $reviewSourcesOnly);
        $this->check(! ($statement['translated'] && self::isVietnamese($statement['original_language'])), 'language_label');

        return $statement;
    }

    /**
     * @param  array<string, string>  $sourceKinds
     */
    private function sourceIds(mixed $sourceIds, array $sourceKinds, bool $reviewSourcesOnly = false): void
    {
        $sourceIds = $this->list($sourceIds);
        $this->check(
            $sourceIds !== [] && array_all($sourceIds, $this->isText(...)) && count(array_unique($sourceIds)) === count($sourceIds),
            'shape',
        );

        foreach ($sourceIds as $sourceId) {
            $this->resolve($sourceId, $sourceKinds, $reviewSourcesOnly);
        }
    }

    /**
     * @param  array<string, string>  $sourceKinds
     */
    private function resolve(string $sourceId, array $sourceKinds, bool $reviewSourcesOnly): void
    {
        $this->check(array_key_exists($sourceId, $sourceKinds), 'source_reference');
        $this->check(! $reviewSourcesOnly || in_array($sourceKinds[$sourceId], self::REVIEW_SOURCE_KINDS, true), 'source_kind');
    }

    /**
     * Every schema key is required and `additionalProperties` is false, so the key set must match exactly.
     *
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private function object(mixed $value, array $keys): array
    {
        $this->check(
            is_array($value) && count($value) === count($keys) && array_diff($keys, array_keys($value)) === [],
            'shape',
        );

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @return list<mixed>
     */
    private function list(mixed $value, int $maxItems = PHP_INT_MAX): array
    {
        $this->check(is_array($value) && array_is_list($value) && count($value) <= $maxItems, 'shape');

        /** @var list<mixed> $value */
        return $value;
    }

    private function isText(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }

    private function isNullableString(mixed $value): bool
    {
        return $value === null || is_string($value);
    }

    private static function isVietnamese(?string $language): bool
    {
        return $language !== null && preg_match('/^vi([-_]|$)/i', $language) === 1;
    }

    private static function isSafeUrl(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);

        if (! str_starts_with($url, 'https://') || ! is_string($host) || $host === '') {
            return false;
        }

        $host = rtrim(strtolower(trim($host, '[]')), '.');

        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return false;
        }

        return filter_var($host, FILTER_VALIDATE_IP) === false
            || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
    }

    /**
     * Lower-cases the scheme and host, drops the fragment and trims a trailing slash.
     */
    private static function normalizeUrl(string $url): string
    {
        $url = explode('#', $url, 2)[0];

        return rtrim(
            (string) preg_replace_callback('~^[a-z][a-z0-9+.-]*://[^/?]+~i', fn (array $match): string => strtolower($match[0]), $url),
            '/',
        );
    }

    private function check(bool $condition, string $reason): void
    {
        if (! $condition) {
            throw IsbnLookupFailed::invalidResponse($reason);
        }
    }
}
