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

final class CatalogSeeder extends Seeder
{
    private const AUTHORS = [
        'Nguyễn Du' => ['biography' => 'Đại thi hào dân tộc, tác giả Truyện Kiều.'],
        'Nguyễn Đình Chiểu' => ['biography' => 'Nhà thơ, nhà giáo yêu nước của Nam Bộ thế kỷ 19.'],
        'Đặng Trần Côn' => ['biography' => 'Danh sĩ thời Lê trung hưng, tác giả nguyên tác chữ Hán của Chinh phụ ngâm.'],
        'Nguyễn Gia Thiều' => ['biography' => 'Nhà thơ, đại thần thời Lê – Trịnh, tác giả Cung oán ngâm khúc.'],
        'Nguyễn Trãi' => ['biography' => 'Nhà văn hóa, nhà thơ và nhà chính trị lỗi lạc của thế kỷ 15.'],
        'Phạm Đình Hổ' => ['biography' => 'Nhà nho, nhà văn cuối Lê – đầu Nguyễn, chuyên khảo cứu văn hóa và lịch sử.'],
        'Ngô gia văn phái' => ['biography' => 'Nhóm tác giả thuộc dòng họ Ngô Thì ở làng Tả Thanh Oai.'],
        'Ngô Sĩ Liên' => ['biography' => 'Sử gia thời Lê sơ, người biên soạn Đại Việt sử ký toàn thư.'],
    ];

    private const GENRES = [
        'lich-su' => 'Lịch sử',
        'tho' => 'Thơ',
        'truyen-tho' => 'Truyện thơ',
        'tuy-but' => 'Tùy bút',
        'van-hoc-co-dien' => 'Văn học cổ điển',
    ];

    public function run(): void
    {
        DB::transaction(function (): void {
            foreach (self::AUTHORS as $name => $attributes) {
                Author::query()->updateOrCreate(
                    ['name' => $name],
                    ['biography' => $attributes['biography']],
                );
            }

            foreach (self::GENRES as $slug => $name) {
                Genre::query()->updateOrCreate(
                    ['slug' => $slug],
                    ['name' => $name, 'is_active' => true],
                );
            }

            foreach ($this->books() as $data) {
                $author = Author::query()->where('name', $data['author'])->sole();
                $book = Book::query()->updateOrCreate(
                    ['slug' => $data['slug']],
                    [
                        'author_id' => $author->id,
                        'title' => $data['title'],
                        'original_title' => $data['original_title'],
                        'country' => 'Vietnam',
                        'original_language' => $data['original_language'],
                        'publication_period' => $data['publication_period'],
                        'structure' => $data['structure'],
                        'historical_setting' => $data['historical_setting'],
                        'synopsis' => $data['synopsis'],
                        'access_level' => $data['access_level'],
                        'price_vnd' => $data['price_vnd'] ?? null,
                        'status' => BookStatus::Published,
                        'published_at' => '2026-01-01 00:00:00',
                    ],
                );

                $genreIds = Genre::query()->whereIn('slug', $data['genres'])->pluck('id');
                $book->genres()->sync($genreIds);

                $book->alternativeTitles()->whereNotIn('title', $data['alternative_titles'])->delete();
                foreach ($data['alternative_titles'] as $title) {
                    $book->alternativeTitles()->updateOrCreate(['title' => $title]);
                }

                $book->keywords()->whereNotIn('value', $data['keywords'])->delete();
                foreach ($data['keywords'] as $keyword) {
                    $book->keywords()->updateOrCreate(['value' => $keyword]);
                }
            }
        });
    }

    /**
     * @return array<int, array{
     *     author: string,
     *     slug: string,
     *     title: string,
     *     original_title: string|null,
     *     original_language: string,
     *     publication_period: string,
     *     structure: string,
     *     historical_setting: string,
     *     synopsis: string,
     *     access_level: BookAccessLevel,
     *     price_vnd?: int,
     *     genres: list<string>,
     *     alternative_titles: list<string>,
     *     keywords: list<string>
     * }>
     */
    private function books(): array
    {
        return [
            [
                'author' => 'Nguyễn Du',
                'slug' => 'truyen-kieu',
                'title' => 'Truyện Kiều',
                'original_title' => 'Đoạn trường tân thanh',
                'original_language' => 'Tiếng Việt (chữ Nôm)',
                'publication_period' => 'Đầu thế kỷ 19',
                'structure' => '3.254 câu thơ lục bát',
                'historical_setting' => 'Một xã hội phong kiến hư cấu, nơi lễ giáo Nho gia và bổn phận gia đình chi phối số phận con người.',
                'synopsis' => 'Thúy Kiều, người con gái tài sắc vẹn toàn, bán mình chuộc cha rồi trải qua mười lăm năm lưu lạc, chia ly và khổ đau.',
                'access_level' => BookAccessLevel::Free,
                'genres' => ['truyen-tho', 'van-hoc-co-dien'],
                'alternative_titles' => ['Kim Vân Kiều truyện'],
                'keywords' => ['đạo hiếu', 'thân phận', 'tình yêu'],
            ],
            [
                'author' => 'Nguyễn Đình Chiểu',
                'slug' => 'luc-van-tien',
                'title' => 'Lục Vân Tiên',
                'original_title' => null,
                'original_language' => 'Tiếng Việt (chữ Nôm)',
                'publication_period' => 'Giữa thế kỷ 19',
                'structure' => 'Truyện thơ lục bát',
                'historical_setting' => 'Một thế giới đạo lý và nghĩa hiệp, lấy cảm hứng từ xã hội Việt Nam truyền thống.',
                'synopsis' => 'Chàng thư sinh Lục Vân Tiên trải qua bao thử thách mà vẫn giữ trọn lòng dũng cảm, trung hiếu, ân nghĩa và chính trực.',
                'access_level' => BookAccessLevel::Free,
                'genres' => ['truyen-tho', 'van-hoc-co-dien'],
                'alternative_titles' => ['Truyện Lục Vân Tiên'],
                'keywords' => ['đạo lý', 'nghĩa hiệp', 'trung hiếu'],
            ],
            [
                'author' => 'Đặng Trần Côn',
                'slug' => 'chinh-phu-ngam',
                'title' => 'Chinh phụ ngâm',
                'original_title' => null,
                'original_language' => 'Hán văn',
                'publication_period' => 'Thế kỷ 18',
                'structure' => 'Khúc ngâm trữ tình',
                'historical_setting' => 'Thời chiến tranh liên miên, trai tráng phải theo việc binh đao xa nhà.',
                'synopsis' => 'Nỗi lòng người vợ có chồng ra trận: nhớ thương, lo âu, mỏi mòn chờ đợi, và cái giá mà chiến tranh bắt con người phải trả.',
                'access_level' => BookAccessLevel::Free,
                'genres' => ['tho', 'van-hoc-co-dien'],
                'alternative_titles' => ['Khúc ngâm người chinh phụ'],
                'keywords' => ['chiến tranh', 'chia ly', 'người phụ nữ'],
            ],
            [
                'author' => 'Nguyễn Gia Thiều',
                'slug' => 'cung-oan-ngam-khuc',
                'title' => 'Cung oán ngâm khúc',
                'original_title' => null,
                'original_language' => 'Tiếng Việt (chữ Nôm)',
                'publication_period' => 'Thế kỷ 18',
                'structure' => 'Khúc ngâm song thất lục bát',
                'historical_setting' => 'Chốn cung đình và hậu cung khép kín thời phong kiến.',
                'synopsis' => 'Lời than của người cung nữ bị nhà vua ruồng bỏ: nỗi sầu muộn, sự vỡ mộng và những câu hỏi về số phận.',
                'access_level' => BookAccessLevel::Free,
                'genres' => ['tho', 'van-hoc-co-dien'],
                'alternative_titles' => ['Khúc ngâm oán trong cung'],
                'keywords' => ['bi kịch', 'cung đình', 'thân phận'],
            ],
            [
                'author' => 'Nguyễn Trãi',
                'slug' => 'quoc-am-thi-tap',
                'title' => 'Quốc âm thi tập',
                'original_title' => null,
                'original_language' => 'Tiếng Việt (chữ Nôm)',
                'publication_period' => 'Thế kỷ 15',
                'structure' => 'Tập thơ viết bằng chữ Nôm',
                'historical_setting' => 'Đầu thời Lê sơ, sau khi đất nước giành lại độc lập.',
                'synopsis' => 'Tập thơ Nôm suy ngẫm về thiên nhiên, việc nước, đời sống thường ngày và lòng nhân nghĩa.',
                'access_level' => BookAccessLevel::Free,
                'genres' => ['tho', 'van-hoc-co-dien'],
                'alternative_titles' => ['Thơ quốc âm Nguyễn Trãi'],
                'keywords' => ['chữ Nôm', 'nhân nghĩa', 'thiên nhiên'],
            ],
            [
                'author' => 'Phạm Đình Hổ',
                'slug' => 'vu-trung-tuy-but',
                'title' => 'Vũ trung tùy bút',
                'original_title' => null,
                'original_language' => 'Hán văn',
                'publication_period' => 'Đầu thế kỷ 19',
                'structure' => 'Tập tùy bút gồm những ghi chép ngắn',
                'historical_setting' => 'Đất Bắc Hà thời trật tự Lê – Trịnh suy tàn.',
                'synopsis' => 'Những ghi chép của tác giả về phong tục, con người, học thuật và các đổi thay của xã hội đương thời.',
                'access_level' => BookAccessLevel::Free,
                'genres' => ['tuy-but', 'van-hoc-co-dien'],
                'alternative_titles' => ['Tùy bút viết trong mưa'],
                'keywords' => ['phong tục', 'Thăng Long', 'xã hội'],
            ],
            [
                'author' => 'Ngô gia văn phái',
                'slug' => 'hoang-le-nhat-thong-chi',
                'title' => 'Hoàng Lê nhất thống chí',
                'original_title' => null,
                'original_language' => 'Hán văn',
                'publication_period' => 'Cuối thế kỷ 18 – đầu thế kỷ 19',
                'structure' => 'Tiểu thuyết lịch sử chương hồi, 17 hồi',
                'historical_setting' => 'Sự sụp đổ của tập đoàn Lê – Trịnh và sự trỗi dậy của phong trào Tây Sơn.',
                'synopsis' => 'Bức tranh lịch sử về thời loạn cuối Lê cùng những con người làm nên biến cố ấy, nổi bật là vua Quang Trung.',
                'access_level' => BookAccessLevel::Free,
                'genres' => ['lich-su', 'van-hoc-co-dien'],
                'alternative_titles' => ['An Nam nhất thống chí'],
                'keywords' => ['Quang Trung', 'Tây Sơn', 'lịch sử'],
            ],
            [
                'author' => 'Ngô Sĩ Liên',
                'slug' => 'dai-viet-su-ky-toan-thu',
                'title' => 'Đại Việt sử ký toàn thư',
                'original_title' => null,
                'original_language' => 'Hán văn',
                'publication_period' => 'Thế kỷ 15',
                'structure' => 'Bộ sử biên niên, chép theo từng triều đại và niên hiệu',
                'historical_setting' => 'Lịch sử Việt Nam từ thời truyền thuyết qua các triều đại nối tiếp.',
                'synopsis' => 'Bộ quốc sử nền tảng, chép lại các sự kiện, các đời vua và những bài học trị nước.',
                'access_level' => BookAccessLevel::Vip,
                'price_vnd' => 49000,
                'genres' => ['lich-su', 'van-hoc-co-dien'],
                'alternative_titles' => ['Toàn thư'],
                'keywords' => ['biên niên', 'sử Việt', 'triều đại'],
            ],
        ];
    }
}
