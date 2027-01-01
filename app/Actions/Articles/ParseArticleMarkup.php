<?php

declare(strict_types=1);

namespace App\Actions\Articles;

/**
 * Reads the line-based article markup the Android editor writes (headings, quotes, lists, dividers, images,
 * paragraphs; inline bold, italic and http(s) links). The body is stored as written and never rendered here.
 */
final class ParseArticleMarkup
{
    public const IMAGE_NAME_PATTERN = '[A-Za-z0-9_-]+\.(?:jpg|png|webp)';

    private const EXCERPT_LENGTH = 300;

    private const WORDS_PER_MINUTE = 200;

    /**
     * @return array{plain_text: string, words: int, reading_minutes: int, excerpt: string, image_names: list<string>}
     */
    public function handle(string $body, string $subtitle = ''): array
    {
        $blocks = $this->blocks($body);
        $plainText = implode("\n", array_filter(array_column($blocks, 'text'), fn (string $text): bool => $text !== ''));
        $words = $this->countWords($plainText);

        $excerpt = $this->stripInline(trim($subtitle));
        if ($excerpt === '') {
            $paragraph = array_values(array_filter($blocks, fn (array $block): bool => $block['type'] === 'paragraph'))[0] ?? null;
            $excerpt = $paragraph['text'] ?? '';
        }

        return [
            'plain_text' => $plainText,
            'words' => $words,
            'reading_minutes' => max(1, (int) ceil($words / self::WORDS_PER_MINUTE)),
            'excerpt' => $this->truncate($excerpt),
            'image_names' => array_values(array_unique(array_filter(array_column($blocks, 'image')))),
        ];
    }

    /**
     * @return list<array{type: string, text: string, image: string|null}>
     */
    private function blocks(string $body): array
    {
        $blocks = [];
        $previousType = null;

        foreach (preg_split('/\R/u', $body) ?: [] as $rawLine) {
            $line = trim($rawLine);

            if ($line === '') {
                $previousType = null;

                continue;
            }

            [$type, $text, $image] = match (true) {
                $line === '---' => ['divider', '', null],
                (bool) preg_match('/^!\[(.*)\]\(('.self::IMAGE_NAME_PATTERN.')\)$/u', $line, $match) => ['image', $match[1], $match[2]],
                (bool) preg_match('/^#{2,3} (.*)$/u', $line, $match) => ['heading', $match[1], null],
                (bool) preg_match('/^> ?(.*)$/u', $line, $match) => ['quote', $match[1], null],
                (bool) preg_match('/^- (.*)$/u', $line, $match) => ['list', $match[1], null],
                (bool) preg_match('/^\d+\. (.*)$/u', $line, $match) => ['list', $match[1], null],
                default => ['paragraph', $line, null],
            };
            $text = $this->stripInline($text);

            // Consecutive quote lines form one quote block.
            if ($type === 'quote' && $previousType === 'quote') {
                $last = array_key_last($blocks);
                $blocks[$last]['text'] = trim($blocks[$last]['text'].' '.$text);
            } else {
                $blocks[] = ['type' => $type, 'text' => $text, 'image' => $image];
            }

            $previousType = $type;
        }

        return $blocks;
    }

    private function stripInline(string $text): string
    {
        $text = (string) preg_replace('/\[([^\]]+)\]\((https?:\/\/[^)\s]+)\)/u', '$1', $text);
        $text = (string) preg_replace('/\*\*(.+?)\*\*/u', '$1', $text);
        $text = (string) preg_replace('/\*(.+?)\*/u', '$1', $text);

        return trim($text);
    }

    private function countWords(string $text): int
    {
        return count(preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    private function truncate(string $text): string
    {
        if (mb_strlen($text) <= self::EXCERPT_LENGTH) {
            return $text;
        }

        $cut = mb_substr($text, 0, self::EXCERPT_LENGTH + 1);
        $lastSpace = mb_strrpos($cut, ' ');

        return rtrim($lastSpace === false || $lastSpace === 0 ? mb_substr($text, 0, self::EXCERPT_LENGTH) : mb_substr($cut, 0, $lastSpace));
    }
}
