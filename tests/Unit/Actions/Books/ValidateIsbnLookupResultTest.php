<?php

declare(strict_types=1);

namespace Tests\Unit\Actions\Books;

use App\Actions\Books\ValidateIsbnLookupResult;
use App\Exceptions\IsbnLookupFailed;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ValidateIsbnLookupResultTest extends TestCase
{
    private const string ISBN = '9780306406157';

    /** Grounding URLs differ from the cited ones only in host case, fragment and trailing slash. */
    private const array GROUNDED_URLS = [
        'https://NHANAM.vn/sach/namiya/',
        'https://www.fahasa.com/catalog/product/view/id/223040#reviews',
        'https://www.goodreads.com/review/show/42',
    ];

    public function test_accepts_a_valid_found_result_unchanged(): void
    {
        $result = self::found();

        $this->assertSame($result, (new ValidateIsbnLookupResult)->handle($result, self::ISBN, self::GROUNDED_URLS));
    }

    public function test_accepts_a_valid_not_found_result(): void
    {
        $result = self::notFound();

        $this->assertSame($result, (new ValidateIsbnLookupResult)->handle($result, self::ISBN, []));
    }

    public function test_accepts_a_found_book_with_publisher_metadata_only_as_coverage_none(): void
    {
        $result = self::found();
        $result['reviews'] = $result['praise'] = $result['criticism'] = [];
        $result['review_coverage'] = 'none';
        $result['limitations'] = ['Chưa tìm thấy review công khai cho sách này.'];

        $this->assertSame($result, (new ValidateIsbnLookupResult)->handle($result, self::ISBN, self::GROUNDED_URLS));
    }

    #[DataProvider('brokenResults')]
    public function test_rejects_the_whole_result_on_any_violation(string $fixture, Closure $break, string $reason): void
    {
        $result = self::$fixture();
        $break($result);

        try {
            (new ValidateIsbnLookupResult)->handle($result, self::ISBN, self::GROUNDED_URLS);
            $this->fail('The result should have been rejected.');
        } catch (IsbnLookupFailed $exception) {
            $this->assertSame('ISBN_LOOKUP_INVALID_RESPONSE', $exception->apiCode);
            $this->assertSame(502, $exception->status);
            $this->assertSame($reason, $exception->reason);
        }
    }

    /**
     * @return array<string, array{string, Closure, string}>
     */
    public static function brokenResults(): array
    {
        return [
            'not a JSON object' => ['found', function (mixed &$result): void {
                $result = 'Xin lỗi, tôi không tìm thấy.';
            }, 'shape'],
            'grounding sent back by the model' => ['found', function (array &$result): void {
                $result['grounding'] = ['search_suggestions_html' => null];
            }, 'shape'],
            'missing top-level key' => ['found', function (array &$result): void {
                unset($result['limitations']);
            }, 'shape'],
            'unknown key in a source' => ['found', function (array &$result): void {
                $result['sources'][0]['provider'] = 'vnexpress';
            }, 'shape'],
            'review with a basis key' => ['found', function (array &$result): void {
                $result['reviews'][0]['basis'] = 'source_summary';
            }, 'shape'],
            'review with source_ids instead of source_id' => ['found', function (array &$result): void {
                unset($result['reviews'][0]['source_id']);
                $result['reviews'][0]['source_ids'] = ['review_1'];
            }, 'shape'],
            'unknown content_type' => ['found', function (array &$result): void {
                $result['reviews'][0]['content_type'] = 'quote';
            }, 'shape'],
            'empty site_name' => ['found', function (array &$result): void {
                $result['sources'][1]['site_name'] = ' ';
            }, 'shape'],
            'publication year as a string' => ['found', function (array &$result): void {
                $result['book']['publication_year'] = '2018';
            }, 'shape'],
            'translated as a string' => ['found', function (array &$result): void {
                $result['praise'][0]['translated'] = 'false';
            }, 'shape'],
            'five reviews' => ['found', function (array &$result): void {
                $result['reviews'] = array_fill(0, 5, $result['reviews'][0]);
            }, 'shape'],
            'four praise bullets' => ['found', function (array &$result): void {
                $result['praise'] = array_fill(0, 4, $result['praise'][0]);
            }, 'shape'],
            'statement without sources' => ['found', function (array &$result): void {
                $result['introduction']['source_ids'] = [];
            }, 'shape'],
            'repeated id in source_ids' => ['found', function (array &$result): void {
                $result['praise'][0]['source_ids'] = ['review_1', 'review_1'];
            }, 'shape'],
            'another ISBN' => ['found', function (array &$result): void {
                $result['input_isbn'] = '0306406152';
            }, 'isbn_mismatch'],
            'unresolved source id' => ['found', function (array &$result): void {
                $result['praise'][0]['source_ids'] = ['review_9'];
            }, 'source_reference'],
            'duplicate source id' => ['found', function (array &$result): void {
                $result['sources'][2]['id'] = 'review_1';
            }, 'source_reference'],
            'review citing a publisher description' => ['found', function (array &$result): void {
                $result['reviews'][0]['source_id'] = 'meta_1';
            }, 'source_kind'],
            'praise citing a publisher description' => ['found', function (array &$result): void {
                $result['praise'][0]['source_ids'] = ['meta_1'];
            }, 'source_kind'],
            'criticism citing a publisher description' => ['found', function (array &$result): void {
                $result['criticism'] = [$result['introduction']];
            }, 'source_kind'],
            'verbatim review of an English original' => ['found', function (array &$result): void {
                $result['reviews'][0]['original_language'] = 'en';
            }, 'language_label'],
            'translated review of a Vietnamese original' => ['found', function (array &$result): void {
                $result['reviews'][1]['original_language'] = 'vi-VN';
            }, 'language_label'],
            'translated statement of a Vietnamese original' => ['found', function (array &$result): void {
                $result['praise'][0]['translated'] = true;
                $result['praise'][0]['original_language'] = 'vi';
            }, 'language_label'],
            'edition note about the work' => ['found', function (array &$result): void {
                $result['edition_notes'][0]['scope'] = 'work';
            }, 'statement_rules'],
            'http source' => ['found', function (array &$result): void {
                $result['sources'][1]['url'] = 'http://www.fahasa.com/catalog/product/view/id/223040';
            }, 'unsafe_url'],
            'localhost source' => ['found', function (array &$result): void {
                $result['sources'][1]['url'] = 'https://localhost/review';
            }, 'unsafe_url'],
            'private IP source' => ['found', function (array &$result): void {
                $result['sources'][1]['url'] = 'https://10.0.0.5/review';
            }, 'unsafe_url'],
            'IPv6 loopback source' => ['found', function (array &$result): void {
                $result['sources'][1]['url'] = 'https://[::1]/review';
            }, 'unsafe_url'],
            'source the search never returned' => ['found', function (array &$result): void {
                $result['sources'][1]['url'] = 'https://www.fahasa.com/catalog/product/view/id/999';
            }, 'citation_mismatch'],
            'found without a book' => ['found', function (array &$result): void {
                $result['book'] = null;
            }, 'found_rules'],
            'found with coverage not_applicable' => ['found', function (array &$result): void {
                $result['review_coverage'] = 'not_applicable';
                $result['limitations'] = ['Không rõ.'];
            }, 'found_rules'],
            'coverage none with reviews' => ['found', function (array &$result): void {
                $result['review_coverage'] = 'none';
                $result['limitations'] = ['Chưa có review.'];
            }, 'coverage_rules'],
            'coverage none without a limitation' => ['found', function (array &$result): void {
                $result['reviews'] = $result['praise'] = $result['criticism'] = [];
                $result['review_coverage'] = 'none';
            }, 'coverage_rules'],
            'coverage limited without a limitation' => ['found', function (array &$result): void {
                $result['review_coverage'] = 'limited';
            }, 'coverage_rules'],
            'not_found with a source' => ['notFound', function (array &$result): void {
                $result['sources'] = [self::found()['sources'][0]];
            }, 'not_found_rules'],
            'not_found without a limitation' => ['notFound', function (array &$result): void {
                $result['limitations'] = [];
            }, 'not_found_rules'],
            'not_found with coverage none' => ['notFound', function (array &$result): void {
                $result['review_coverage'] = 'none';
            }, 'not_found_rules'],
        ];
    }

    /**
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
            'introduction' => self::statement('Một tiệm tạp hóa cũ nhận những lá thư xin lời khuyên.', ['meta_1']),
            'reviews' => [
                [
                    'text' => 'Đây là quyển sách đã để lại cảm xúc trong tôi rất nhiều',
                    'content_type' => 'verbatim',
                    'scope' => 'work',
                    'source_id' => 'review_1',
                    'original_language' => 'vi',
                ],
                [
                    'text' => 'Các câu chuyện kết nối khéo léo, nhưng phần đầu hơi chậm.',
                    'content_type' => 'translated_abridged',
                    'scope' => 'work',
                    'source_id' => 'review_2',
                    'original_language' => 'en',
                ],
            ],
            'praise' => [self::statement('Các câu chuyện được kết nối khéo léo.', ['review_1', 'review_2'])],
            'criticism' => [],
            'edition_notes' => [
                ['scope' => 'edition'] + self::statement('Bản này có bìa mềm, theo giới thiệu của Nhã Nam.', ['meta_1']),
            ],
            'review_coverage' => 'available',
            'limitations' => [],
            'sources' => [
                self::source('meta_1', 'Nhã Nam', 'publisher_description', 'https://nhanam.vn/sach/namiya'),
                self::source('review_1', 'Fahasa', 'reader_review', 'https://www.fahasa.com/catalog/product/view/id/223040'),
                self::source('review_2', 'Goodreads', 'reader_review', 'https://www.goodreads.com/review/show/42'),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function notFound(): array
    {
        return [
            'status' => 'not_found',
            'input_isbn' => self::ISBN,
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

    /**
     * @param  list<string>  $sourceIds
     * @return array<string, mixed>
     */
    private static function statement(string $text, array $sourceIds): array
    {
        return [
            'text' => $text,
            'basis' => 'source_summary',
            'scope' => 'work',
            'source_ids' => $sourceIds,
            'original_language' => 'vi',
            'translated' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function source(string $id, string $siteName, string $kind, string $url): array
    {
        return [
            'id' => $id,
            'site_name' => $siteName,
            'kind' => $kind,
            'title' => "Trang {$siteName}",
            'url' => $url,
            'author' => null,
            'language' => 'vi',
        ];
    }
}
