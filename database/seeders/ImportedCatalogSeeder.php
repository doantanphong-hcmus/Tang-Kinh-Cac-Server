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
                ['hong-lau-mong-tap-1', 'Hồng Lâu Mộng (Tập 1)', 'Tào Tuyết Cần', BookAccessLevel::Free, null, 'Mối tình bi kịch giữa Giả Bảo Ngọc và Lâm Đại Ngọc, giữa cảnh thịnh suy của một đại gia tộc quyền quý.'],
                ['tam-quoc-dien-nghia', 'Tam Quốc Diễn Nghĩa', 'La Quán Trung', BookAccessLevel::Vip, 49000, 'Gần một trăm năm tranh hùng giữa ba nước Ngụy, Thục, Ngô, với những mưu lược và anh hùng lừng danh.'],
                ['tay-du-ky', 'Tây Du Ký', 'Ngô Thừa Ân', BookAccessLevel::Premium, 59000, 'Đường Tăng cùng Tôn Ngộ Không, Trư Bát Giới, Sa Tăng vượt qua tám mươi mốt kiếp nạn để sang Tây Trúc thỉnh kinh.'],
                ['thuy-hu', 'Thủy Hử', 'Thi Nại Am', BookAccessLevel::Free, null, 'Một trăm lẻ tám anh hùng hảo hán tụ nghĩa ở Lương Sơn Bạc, chống lại đám quan lại tham nhũng cuối đời Bắc Tống.'],
            ] as [$slug, $title, $authorName, $accessLevel, $priceVnd, $synopsis]) {
                $author = Author::query()->firstOrCreate(['name' => $authorName]);
                $book = Book::query()->updateOrCreate(
                    ['slug' => $slug],
                    [
                        'author_id' => $author->id,
                        'title' => $title,
                        'country' => 'China',
                        'original_language' => 'Tiếng Hán',
                        'synopsis' => $synopsis,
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
