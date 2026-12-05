<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\BookAccessLevel;
use App\BookStatus;
use App\Models\Author;
use App\Models\Book;
use App\Models\Genre;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class ImportedCatalogSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $genre = Genre::query()->updateOrCreate(
                ['slug' => 'tieu-thuyet-co-dien'],
                ['name' => 'Tiểu thuyết cổ điển', 'is_active' => true],
            );

            foreach ([
                ['hong-lau-mong-tap-1', 'Hồng Lâu Mộng (Tập 1)', 'Tào Tuyết Cần', BookAccessLevel::Free, null],
                ['tam-quoc-dien-nghia', 'Tam Quốc Diễn Nghĩa', 'La Quán Trung', BookAccessLevel::Vip, 49000],
                ['tay-du-ky', 'Tây Du Ký', 'Ngô Thừa Ân', BookAccessLevel::Premium, 59000],
                ['thuy-hu', 'Thủy Hử', 'Thi Nại Am', BookAccessLevel::Free, null],
            ] as [$slug, $title, $authorName, $accessLevel, $priceVnd]) {
                $author = Author::query()->firstOrCreate(['name' => $authorName]);
                $book = Book::query()->updateOrCreate(
                    ['slug' => $slug],
                    [
                        'author_id' => $author->id,
                        'title' => $title,
                        'country' => 'China',
                        'original_language' => 'Chinese',
                        'synopsis' => "EPUB edition of {$title}.",
                        'access_level' => $accessLevel,
                        'price_vnd' => $priceVnd,
                        'status' => BookStatus::Published,
                        'published_at' => '2026-11-25 14:15:24',
                    ],
                );
                $book->genres()->sync([$genre->id]);
            }
        });
    }
}
