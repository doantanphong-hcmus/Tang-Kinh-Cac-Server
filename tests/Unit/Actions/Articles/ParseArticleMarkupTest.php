<?php

declare(strict_types=1);

namespace Tests\Unit\Actions\Articles;

use App\Actions\Articles\ParseArticleMarkup;
use App\Models\ArticleComment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ParseArticleMarkupTest extends TestCase
{
    public function test_plain_text_keeps_labels_and_captions_and_drops_markers(): void
    {
        $parsed = (new ParseArticleMarkup)->handle(implode("\n", [
            '## Tiêu đề',
            'Đoạn **đậm** và *nghiêng* có [liên kết](https://example.com/a).',
            '> Dòng một',
            '> dòng hai',
            '- Gạch đầu dòng',
            '12. Đánh số',
            '---',
            '![Chú thích ảnh](abc_1-2.png)',
            '![Không phải ảnh](../x.gif)',
        ]));

        $this->assertSame(implode("\n", [
            'Tiêu đề',
            'Đoạn đậm và nghiêng có liên kết.',
            'Dòng một dòng hai',
            'Gạch đầu dòng',
            'Đánh số',
            'Chú thích ảnh',
            '![Không phải ảnh](../x.gif)',
        ]), $parsed['plain_text']);
        $this->assertSame(['abc_1-2.png'], $parsed['image_names']);
        $this->assertSame('Đoạn đậm và nghiêng có liên kết.', $parsed['excerpt']);
    }

    public function test_reading_minutes_round_up_per_200_words_with_a_minimum_of_one(): void
    {
        $parse = new ParseArticleMarkup;

        $this->assertSame(1, $parse->handle('một')['reading_minutes']);
        $this->assertSame(1, $parse->handle(str_repeat('chữ ', 200))['reading_minutes']);
        $this->assertSame(2, $parse->handle(str_repeat('chữ ', 201))['reading_minutes']);
    }

    public function test_excerpt_prefers_the_subtitle_and_cuts_on_a_word_boundary(): void
    {
        $parse = new ParseArticleMarkup;

        $this->assertSame('Phụ đề đậm', $parse->handle('Đoạn đầu.', 'Phụ đề **đậm**')['excerpt']);

        $excerpt = $parse->handle(str_repeat('abcdefghi ', 40))['excerpt'];
        $this->assertSame(299, mb_strlen($excerpt));
        $this->assertStringEndsWith('abcdefghi', $excerpt);
    }

    #[DataProvider('wilsonScores')]
    public function test_wilson_lower_bound_matches_the_spec_table(int $likes, int $dislikes, float $expected): void
    {
        $this->assertEqualsWithDelta($expected, ArticleComment::wilsonScore($likes, $dislikes), 0.005);
    }

    /**
     * @return array<string, array{int, int, float}>
     */
    public static function wilsonScores(): array
    {
        return [
            '1/0' => [1, 0, 0.21],
            '10/0' => [10, 0, 0.72],
            '6/4' => [6, 4, 0.31],
            '600/400' => [600, 400, 0.57],
            '99/1' => [99, 1, 0.95],
            '0/3' => [0, 3, 0.0],
            'no votes' => [0, 0, 0.0],
        ];
    }
}
