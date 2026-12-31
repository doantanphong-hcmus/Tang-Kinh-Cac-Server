<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Models\Author;
use App\Models\Book;
use App\Models\Genre;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class BookLocalizationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Book $book;

    protected function setUp(): void
    {
        parent::setUp();

        Sanctum::actingAs(User::factory()->create());
        $this->book = Book::factory()->published()->for(Author::factory()->state(['name' => 'Nguyễn Du']))->create([
            'title' => 'Truyện Kiều',
            'structure' => '3.254 câu thơ lục bát',
            'synopsis' => 'Thúy Kiều bán mình chuộc cha.',
            'translations' => [
                'zh' => ['structure' => '六八体诗', 'synopsis' => '翠翘卖身赎父。'],
                'ja' => ['synopsis' => 'キエウは父を救うため身を売る。'],
            ],
        ]);
        $this->book->genres()->attach(Genre::factory()->create([
            'name' => 'Truyện thơ',
            'translations' => ['zh' => ['name' => '叙事诗']],
        ]));
    }

    public function test_texts_follow_the_requested_language_and_names_never_change(): void
    {
        $this->detail('zh-CN,zh;q=0.9,en;q=0.8')
            ->assertHeader('Content-Language', 'zh')
            ->assertJsonPath('data.synopsis', '翠翘卖身赎父。')
            ->assertJsonPath('data.structure', '六八体诗')
            ->assertJsonPath('data.genres.0.name', '叙事诗')
            ->assertJsonPath('data.title', 'Truyện Kiều')
            ->assertJsonPath('data.author.name', 'Nguyễn Du');

        $this->getJson('/api/v1/genres', ['Accept-Language' => 'zh'])
            ->assertJsonPath('data.0.name', '叙事诗');
    }

    public function test_a_missing_translation_falls_back_to_vietnamese_field_by_field(): void
    {
        $this->detail('ja')
            ->assertHeader('Content-Language', 'ja')
            ->assertJsonPath('data.synopsis', 'キエウは父を救うため身を売る。')
            ->assertJsonPath('data.structure', '3.254 câu thơ lục bát')
            ->assertJsonPath('data.genres.0.name', 'Truyện thơ');

        $this->detail('ko')
            ->assertHeader('Content-Language', 'ko')
            ->assertJsonPath('data.synopsis', 'Thúy Kiều bán mình chuộc cha.');
    }

    public function test_no_header_or_an_unsupported_language_means_vietnamese(): void
    {
        foreach ([null, 'en-US', 'fr;q=0.5', '???'] as $acceptLanguage) {
            $this->detail($acceptLanguage)
                ->assertOk()
                ->assertHeader('Content-Language', 'vi')
                ->assertJsonPath('data.synopsis', 'Thúy Kiều bán mình chuộc cha.');
        }
    }

    private function detail(?string $acceptLanguage): TestResponse
    {
        return $this->getJson("/api/v1/books/{$this->book->id}", $acceptLanguage === null ? [] : ['Accept-Language' => $acceptLanguage]);
    }
}
