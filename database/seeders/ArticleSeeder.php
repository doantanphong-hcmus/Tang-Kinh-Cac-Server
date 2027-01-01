<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Actions\Articles\ParseArticleMarkup;
use App\Models\Article;
use App\Models\ArticleComment;
use App\Models\ArticleImage;
use App\Models\User;
use App\UserRole;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Local demo articles: replaces every article with 14 fixed ones (1–31/12/2026) by six writers,
 * each with a generated gradient cover, plus ranked comments whose vote totals are set directly.
 * Runs after CommunitySeeder, whose members comment here.
 */
final class ArticleSeeder extends Seeder
{
    public function run(ParseArticleMarkup $parseArticleMarkup): void
    {
        $passwordHash = config('seeding.demo_password_hash');
        if (! app()->environment('local', 'testing') || ! is_string($passwordHash) || $passwordHash === '') {
            return;
        }

        $userIds = User::query()->whereIn('email', array_map(fn (string $username): string => "{$username}@example.test", [
            'dongta', 'thuha', 'quachgia', 'taydoc', 'baccai', 'minhkhang', 'baongoc', 'giahuy', 'reader',
        ]))->get()->mapWithKeys(fn (User $user): array => [strstr((string) $user->email, '@', true) => $user->getKey()])->all();

        foreach (self::writers() as $index => [$username, $fullName, $birthDate]) {
            $user = User::query()->firstOrCreate(
                ['email' => "{$username}@example.test"],
                [
                    'full_name' => $fullName,
                    'username' => $username,
                    'username_normalized' => $username,
                    'birth_date' => $birthDate,
                    'phone_number' => '+84900000'.(201 + $index),
                    'password' => $passwordHash,
                ],
            );
            $user->email_verified_at = '2026-01-01 00:00:00';
            $user->role = UserRole::Reader;
            $user->save();
            $userIds[$username] = $user->getKey();
        }

        DB::transaction(function () use ($userIds, $parseArticleMarkup): void {
            // Cascades to images, comments, votes, reports and reading progress.
            Article::query()->delete();

            $articleIds = [];
            foreach (self::articles() as $key => $entry) {
                [$time, $author, $featured, $colors, $title, $subtitle, $body] = $entry;
                $publishedAt = Carbon::parse($time, 'Asia/Ho_Chi_Minh')->utc();
                $parsed = $parseArticleMarkup->handle($body, $subtitle);

                $article = Article::query()->forceCreate([
                    'author_id' => $userIds[$author],
                    'title' => $title,
                    'subtitle' => $subtitle,
                    'body' => $body,
                    'plain_text' => $parsed['plain_text'],
                    'excerpt' => $parsed['excerpt'],
                    'reading_minutes' => $parsed['reading_minutes'],
                    'is_featured' => $featured,
                    'published_at' => $publishedAt,
                    'created_at' => $publishedAt,
                    'updated_at' => $publishedAt,
                ]);
                $articleIds[$key] = $article->getKey();

                $cover = self::storeImage($article, "{$key}-bia.png", $colors);
                $article->forceFill(['cover_image_id' => $cover->getKey()])->save();
                foreach ($parsed['image_names'] as $index => $name) {
                    self::storeImage($article, $name, array_reverse($colors), 360 + 40 * $index);
                }

                foreach ($entry[7] ?? [] as [$minutes, $commenter, $text, $likes, $dislikes]) {
                    $commentedAt = $publishedAt->copy()->addMinutes($minutes);
                    ArticleComment::query()->forceCreate([
                        'article_id' => $article->getKey(),
                        'author_id' => $userIds[$commenter],
                        'body' => $text,
                        'like_count' => $likes,
                        'dislike_count' => $dislikes,
                        'score' => ArticleComment::wilsonScore($likes, $dislikes),
                        'created_at' => $commentedAt,
                        'updated_at' => $commentedAt,
                    ]);
                }
            }

            // The demo reader follows two writers and has opened two articles.
            foreach (['lamkhe', 'tunglam'] as $followed) {
                DB::table('community_follows')->insertOrIgnore([
                    'follower_id' => $userIds['reader'],
                    'followed_id' => $userIds[$followed],
                    'created_at' => '2026-12-01 00:00:00',
                ]);
            }
            foreach (['doc-cham' => 35, 'sach-noi' => 100] as $key => $percent) {
                DB::table('article_progress')->insert([
                    'user_id' => $userIds['reader'],
                    'article_id' => $articleIds[$key],
                    'percent' => $percent,
                    'updated_at' => '2026-12-31 12:00:00',
                ]);
            }
        });
    }

    /**
     * @param  array{0: array{int, int, int}, 1: array{int, int, int}}  $colors
     */
    private static function storeImage(Article $article, string $name, array $colors, int $hueShift = 0): ArticleImage
    {
        $png = self::gradientPng(480, 270, $colors[0], $colors[1], $hueShift);
        Storage::disk('community')->put("articles/{$name}", $png);

        return ArticleImage::query()->forceCreate([
            'owner_id' => $article->author_id,
            'article_id' => $article->getKey(),
            'name' => $name,
            'mime_type' => 'image/png',
            'size' => strlen($png),
        ]);
    }

    /**
     * A diagonal two-colour gradient as a PNG, built by hand because the server has no GD extension.
     *
     * @param  array{int, int, int}  $from
     * @param  array{int, int, int}  $to
     */
    public static function gradientPng(int $width, int $height, array $from, array $to, int $bandAt = 0): string
    {
        $raw = '';
        for ($y = 0; $y < $height; $y++) {
            $raw .= "\0";
            for ($x = 0; $x < $width; $x++) {
                $t = ($x / $width + $y / $height) / 2;
                // A soft lighter band gives inline pictures a shape of their own.
                $light = $bandAt > 0 && abs($x + $y - $bandAt) < 30 ? 40 : 0;
                foreach ([0, 1, 2] as $channel) {
                    $raw .= chr(min(255, (int) round($from[$channel] + ($to[$channel] - $from[$channel]) * $t) + $light));
                }
            }
        }

        $chunk = fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1a\n"
            .$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))
            .$chunk('IDAT', (string) gzcompress($raw, 9))
            .$chunk('IEND', '');
    }

    /**
     * @return list<array{string, string, string}>
     */
    private static function writers(): array
    {
        return [
            ['lamkhe', 'Lâm Khê', '1992-07-04'],
            ['minhtriet', 'Minh Triết', '1986-10-19'],
            ['tunglam', 'Tùng Lâm', '1990-03-30'],
            ['hoaian', 'Hoài An', '1995-12-08'],
        ];
    }

    /**
     * Each entry is [Vietnam time, writer, featured, cover colours, title, subtitle, body, comments?];
     * a comment is [minutes after publishing, commenter, text, likes, dislikes].
     *
     * @return array<string, array{0: string, 1: string, 2: bool, 3: array{0: array{int, int, int}, 1: array{int, int, int}}, 4: string, 5: string, 6: string, 7?: list<array{int, string, string, int, int}>}>
     */
    private static function articles(): array
    {
        return [
            'tay-du-ky' => ['2026-12-30 20:00', 'minhtriet', true, [[180, 60, 40], [240, 190, 90]],
                'Tây Du Ký: tám mươi mốt kiếp nạn và một lòng kiên nhẫn',
                'Đọc lại Ngô Thừa Ân khi đã đi làm mới thấy mỗi kiếp nạn là một bài học về sự bền bỉ.',
                <<<'MD'
                Hồi nhỏ tôi xem Tây Du Ký vì Tôn Ngộ Không đánh yêu quái rất đã mắt. Lớn lên đọc lại nguyên tác, tôi mới thấy con đường thỉnh kinh dài mười bốn năm ấy thật ra là câu chuyện về **sự kiên nhẫn**.

                ## Bốn thầy trò, bốn tính cách

                - Đường Tăng hiền lành nhưng cố chấp.
                - Ngộ Không tài giỏi mà nóng nảy.
                - Bát Giới ham ăn, hay than thở.
                - Sa Tăng ít nói, lặng lẽ gánh hành lý.

                ![Bốn thầy trò trên đường về Tây Trúc](tay-du-ky-minh-hoa.png)

                > Không có kiếp nạn nào là thừa, vì thiếu một nạn thì chưa thành chính quả.

                Mỗi người chúng ta cũng đang đi trên *con đường thỉnh kinh* của riêng mình: công việc, gia đình, những mục tiêu tưởng như rất xa. Điều quan trọng không phải là tránh được kiếp nạn, mà là vẫn bước tiếp sau mỗi lần vấp ngã.
                MD,
                [
                    [15, 'dongta', 'Đọc xong mới thấy Sa Tăng mới là người đáng nể nhất đoàn, gánh cả hành lý lẫn tâm trạng của mọi người.', 41, 9],
                    [40, 'thuha', 'Bài viết nhẹ nhàng mà thấm. Mình sẽ tìm đọc lại bản dịch đầy đủ.', 12, 1],
                    [70, 'quachgia', 'Tám mươi mốt kiếp nạn, mình mới qua được kiếp thứ hai là deadline thứ Hai.', 1, 0],
                    [95, 'taydoc', 'Ngộ Không mạnh vậy sao không cõng sư phụ bay thẳng tới Tây Trúc cho nhanh?', 5, 7],
                    [120, 'baccai', 'Dài quá, tóm tắt giùm đi.', 0, 4],
                ],
            ],
            'doc-cham' => ['2026-12-29 07:30', 'lamkhe', true, [[40, 90, 120], [120, 200, 190]],
                'Đọc chậm trong thời đại lướt nhanh',
                'Một trang sách đọc kỹ đáng giá hơn trăm bài đăng lướt qua.',
                <<<'MD'
                Mỗi sáng tôi mở điện thoại và lướt qua hàng chục tiêu đề trước khi kịp đánh răng. Đến cuối ngày, tôi gần như không nhớ mình đã đọc gì.

                ## Đọc chậm là gì?

                Đọc chậm không có nghĩa là đọc ít chữ mỗi phút. Đó là cho phép mình *dừng lại* ở một câu văn hay, gạch chân nó, và tự hỏi vì sao nó chạm vào mình.

                ### Ba thói quen nhỏ

                1. Tắt thông báo trong ba mươi phút đọc sách.
                2. Luôn có một cây bút chì bên cạnh.
                3. Đọc to một đoạn ngắn trước khi gấp sách.

                ---

                Tôi không chống lại việc lướt nhanh. Nhưng tôi muốn mỗi ngày có ít nhất một khoảng lặng dành cho **những trang giấy chậm rãi**.
                MD,
                [
                    [30, 'minhkhang', 'Cây bút chì là bí quyết thật sự, đọc mà không gạch chân là quên ngay.', 8, 0],
                    [55, 'baongoc', 'Mình thử tắt thông báo rồi, ba mươi phút đầu khó chịu lắm nhưng sau đó rất thích.', 3, 1],
                ],
            ],
            'mua-mua' => ['2026-12-27 21:15', 'lamkhe', false, [[70, 80, 110], [160, 170, 200]],
                'Những trang sách mùa mưa',
                '',
                <<<'MD'
                Sài Gòn vào mùa mưa, chiều nào cũng có một cơn mưa rào bất chợt. Tôi có thói quen giữ trong ba lô một cuốn sách mỏng để đọc khi trú mưa dưới mái hiên quán cà phê.

                Những cuốn sách tôi đọc trong mùa mưa thường là truyện ngắn: đủ ngắn để kết thúc trước khi trời tạnh, đủ sâu để theo tôi suốt quãng đường về nhà.

                > Mưa rồi sẽ tạnh, nhưng câu chuyện thì ở lại.

                Năm nay tôi đã đọc xong mười hai tập truyện ngắn chỉ nhờ những cơn mưa. Có lẽ tôi nên cảm ơn bầu trời.
                MD,
            ],
            'nhat-ky-doc' => ['2026-12-24 09:00', 'lamkhe', false, [[90, 60, 120], [200, 150, 210]],
                'Viết nhật ký đọc sách: bắt đầu từ ba câu hỏi',
                'Không cần viết cảm nhận dài, chỉ cần trả lời ba câu hỏi sau mỗi chương.',
                <<<'MD'
                Nhiều bạn hỏi tôi làm sao nhớ được nội dung những cuốn sách đã đọc từ nhiều năm trước. Bí quyết của tôi là một cuốn sổ nhỏ và ba câu hỏi đơn giản.

                ## Ba câu hỏi

                1. Chương này nói về điều gì, trong một câu?
                2. Câu văn nào khiến tôi muốn đọc lại?
                3. Điều gì tôi có thể làm khác đi từ ngày mai?

                Nếu muốn tìm hiểu thêm, bạn có thể đọc [bài viết về sách trên Wikipedia](https://vi.wikipedia.org/wiki/S%C3%A1ch) rồi tự ghi lại ba câu trả lời.

                Sau một năm, cuốn sổ của tôi trở thành **một cuốn sách thứ hai**, do chính tôi viết.
                MD,
            ],
            'truyen-kieu' => ['2026-12-20 19:45', 'lamkhe', true, [[120, 40, 70], [230, 150, 160]],
                'Nguyễn Du và nỗi buồn không tên trong Truyện Kiều',
                'Hơn hai trăm năm, ba nghìn hai trăm năm mươi bốn câu lục bát vẫn khiến người đọc rưng rưng.',
                <<<'MD'
                Có những nỗi buồn không thể gọi tên, và Nguyễn Du đã dành cả Truyện Kiều để viết về nó.

                > Trăm năm trong cõi người ta,
                > Chữ tài chữ mệnh khéo là ghét nhau.

                Hai câu mở đầu đã nói hết số phận của Thúy Kiều: tài sắc vẹn toàn nhưng cuộc đời trôi nổi mười lăm năm. Điều khiến tôi xúc động không phải là bi kịch, mà là cách Nguyễn Du *thương* nhân vật của mình.

                ## Vì sao vẫn nên đọc Truyện Kiều hôm nay?

                - Ngôn ngữ lục bát đẹp và giàu nhạc tính.
                - Những câu hỏi về phẩm giá con người vẫn còn nguyên giá trị.
                - Mỗi lần đọc lại, ta lại thấy một Thúy Kiều khác.
                MD,
                [
                    [25, 'thuha', 'Hồi cấp ba học thuộc lòng cả đoạn Kiều ở lầu Ngưng Bích, giờ đọc lại vẫn thấy nghẹn.', 6, 0],
                ],
            ],
            'tam-quoc' => ['2026-12-18 08:10', 'minhtriet', false, [[60, 70, 50], [170, 160, 110]],
                'Tam Quốc diễn nghĩa: bài học về người dùng người',
                'Lưu Bị không giỏi võ, không giỏi mưu, nhưng giỏi nhất là giữ được người tài.',
                <<<'MD'
                Đọc Tam Quốc nhiều lần, tôi luôn tự hỏi vì sao một người như Lưu Bị, không giỏi võ như Quan Vũ cũng không giỏi mưu như Gia Cát Lượng, lại có thể dựng nên cơ nghiệp nhà Thục.

                ## Ba lần đến lều cỏ

                Câu chuyện **tam cố thảo lư** cho thấy Lưu Bị hiểu giá trị của người tài. Ông sẵn sàng hạ mình, kiên nhẫn chờ đợi, và khi đã tin thì tin trọn vẹn.

                ## Bài học cho người quản lý hôm nay

                - Tôn trọng người giỏi hơn mình.
                - Giao việc rồi thì tin tưởng.
                - Giữ lời hứa, kể cả khi bất lợi.

                Có lẽ đó là lý do Tam Quốc vẫn được đọc trong các lớp học quản trị hiện đại.
                MD,
            ],
            'doc-lai' => ['2026-12-12 22:00', 'minhtriet', false, [[50, 50, 60], [150, 140, 130]],
                'Vì sao ta đọc lại sách cũ',
                '',
                <<<'MD'
                Có người bảo đọc lại sách cũ là phí thời gian, vì còn biết bao nhiêu sách mới đang chờ. Tôi lại nghĩ khác.

                Cuốn sách không thay đổi, nhưng người đọc thì có. Năm mười lăm tuổi tôi đọc *Hoàng tử bé* như một câu chuyện cổ tích. Năm ba mươi tuổi đọc lại, tôi khóc ở đoạn con cáo nói về sự thuần hóa.

                > Người ta không bao giờ tắm hai lần trên cùng một dòng sông.

                Đọc lại sách cũ là cách để gặp lại chính mình của nhiều năm trước, và thấy mình đã đi được bao xa.
                MD,
            ],
            'sach-noi' => ['2026-12-28 12:00', 'tunglam', true, [[30, 110, 80], [150, 220, 140]],
                'Sách nói có phải là đọc sách?',
                'Nghe một cuốn sách trên đường đi làm có được tính là đã đọc nó hay không?',
                <<<'MD'
                Mỗi ngày tôi mất gần một tiếng ngồi trên xe buýt. Từ khi chuyển sang nghe sách nói, tôi hoàn thành được gấp đôi số sách mỗi năm. Nhưng một người bạn bảo tôi: *nghe thì không phải là đọc*.

                ## Lý lẽ của hai bên

                - Người phản đối cho rằng nghe dễ xao nhãng và khó ghi nhớ.
                - Người ủng hộ cho rằng trước khi có chữ viết, con người đã kể chuyện bằng lời.

                ## Kết luận của tôi

                Sách nói và sách giấy không thay thế nhau. Tôi nghe tiểu thuyết và hồi ký, nhưng vẫn đọc bản giấy với những cuốn cần **suy ngẫm và ghi chép**.

                ---

                Điều quan trọng nhất vẫn là câu chuyện đến được với bạn, bằng mắt hay bằng tai.
                MD,
                [
                    [20, 'giahuy', 'Mình nghe sách nói khi chạy bộ, một công đôi việc.', 4, 0],
                    [45, 'dongta', 'Nghe sách mà ngủ quên thì có tính không?', 2, 2],
                ],
            ],
            'triet-hoc' => ['2026-12-15 20:30', 'tunglam', false, [[40, 40, 90], [110, 120, 200]],
                'Năm cuốn sách nhập môn triết học cho người bận rộn',
                'Không cần bằng cấp, chỉ cần tò mò và mỗi ngày hai mươi phút.',
                <<<'MD'
                Triết học nghe có vẻ khô khan, nhưng thật ra nó bắt đầu từ những câu hỏi rất đời thường: sống thế nào là tốt, hạnh phúc là gì, vì sao ta tồn tại.

                ## Danh sách gợi ý

                1. *Thế giới của Sophie*, một cuốn tiểu thuyết dẫn dắt qua lịch sử triết học.
                2. *Suy tưởng* của Marcus Aurelius, những ghi chép của một hoàng đế.
                3. *Đạo Đức Kinh* của Lão Tử, ngắn mà sâu.
                4. *Luận ngữ*, những cuộc đối thoại của Khổng Tử và học trò.
                5. *Huyền thoại Sisyphus* của Albert Camus.

                Hãy bắt đầu với cuốn nào khiến bạn tò mò nhất, và đừng ngại đọc chậm.
                MD,
            ],
            'thu-vien-nho' => ['2026-12-06 16:00', 'tunglam', false, [[110, 80, 50], [210, 180, 130]],
                'Thư viện nhỏ ở góc phòng',
                'Một kệ sách gỗ, một chiếc ghế và một ngọn đèn vàng là đủ.',
                <<<'MD'
                Căn phòng trọ của tôi chỉ rộng mười hai mét vuông, nhưng tôi vẫn dành một góc nhỏ làm thư viện riêng.

                ## Những thứ cần có

                - Một kệ sách vừa tầm với, không cần quá lớn.
                - Một chiếc ghế ngồi lâu không mỏi lưng.
                - Một ngọn đèn ánh vàng dịu mắt.

                Tôi sắp xếp sách theo tâm trạng thay vì theo thể loại: kệ trên cho những ngày vui, kệ dưới cho những ngày cần được an ủi.

                > Một căn phòng không có sách giống như một cơ thể không có linh hồn.

                Góc nhỏ ấy đã trở thành nơi tôi thích nhất trong cả thành phố.
                MD,
            ],
            'kim-dung' => ['2026-12-22 21:00', 'hoaian', false, [[130, 30, 30], [220, 120, 60]],
                'Kim Dung và những nhân vật không hoàn hảo',
                'Vi Tiểu Bảo, Dương Quá, Lệnh Hồ Xung: ai cũng có khuyết điểm, và vì thế ta thương họ.',
                <<<'MD'
                Điều làm tôi mê truyện Kim Dung không phải là những chiêu thức võ công, mà là các nhân vật chính đều **không hoàn hảo**.

                ## Những anh hùng có khuyết điểm

                - Dương Quá ngang bướng, từng oán hận cả thế gian.
                - Lệnh Hồ Xung phóng khoáng đến mức bị sư môn trục xuất.
                - Vi Tiểu Bảo thì gian xảo, ham tiền, nhưng rất trọng nghĩa khí.

                Chính những khuyết điểm ấy khiến họ giống con người thật hơn. Ta thấy mình trong họ, và tin rằng người bình thường cũng có thể làm nên chuyện lớn.

                Bạn thích nhân vật nào nhất trong thế giới kiếm hiệp của Kim Dung?
                MD,
                [
                    [35, 'dongta', 'Đông Tà Hoàng Dược Sư mới là nhân vật hay nhất, tôi nói vậy thôi chứ không có ý gì đâu.', 9, 3],
                    [60, 'taydoc', 'Tây Độc cũng có nỗi khổ riêng mà ít ai hiểu.', 3, 5],
                ],
            ],
            'doc-cung-con' => ['2026-12-03 20:45', 'hoaian', false, [[200, 120, 140], [250, 210, 180]],
                'Đọc sách cùng con trước giờ ngủ',
                'Mười lăm phút mỗi tối, món quà đơn giản nhất cha mẹ có thể tặng con.',
                <<<'MD'
                Con gái tôi năm nay bốn tuổi. Từ khi con hai tuổi, tối nào hai mẹ con cũng đọc một cuốn truyện tranh trước khi ngủ.

                ## Những điều tôi học được

                1. Để con chọn sách, kể cả khi đó là cuốn đã đọc đến lần thứ năm mươi.
                2. Đọc bằng nhiều giọng khác nhau cho từng nhân vật.
                3. Dừng lại hỏi con: *theo con chuyện gì sẽ xảy ra tiếp theo?*

                Giờ đây con đã tự cầm sách, chỉ vào từng bức tranh và kể lại câu chuyện theo cách của riêng con.

                Mười lăm phút mỗi tối không nhiều, nhưng đó là khoảng thời gian tôi trân quý nhất trong ngày.
                MD,
            ],
            'khong-mang-xa-hoi' => ['2026-12-10 07:00', 'thuha', false, [[60, 100, 140], [180, 210, 230]],
                'Một tháng không mạng xã hội, chỉ đọc sách',
                'Ba mươi ngày, chín cuốn sách và một giấc ngủ ngon hơn hẳn.',
                <<<'MD'
                Tháng trước tôi quyết định xóa hết ứng dụng mạng xã hội khỏi điện thoại và thay bằng một ứng dụng đọc sách.

                ## Tuần đầu tiên

                Tôi cầm điện thoại lên vô thức hơn năm mươi lần mỗi ngày. Cảm giác bồn chồn như thiếu một thứ gì đó.

                ## Tuần thứ ba

                Tôi bắt đầu đọc được một mạch hai tiếng không gián đoạn, điều tôi chưa làm được từ thời sinh viên.

                ## Kết quả

                - Chín cuốn sách đọc xong.
                - Ngủ sớm hơn gần một tiếng.
                - Nói chuyện với gia đình nhiều hơn.

                Tôi không nghĩ mình sẽ bỏ mạng xã hội mãi mãi, nhưng chắc chắn sẽ dùng nó **có chủ đích** hơn.
                MD,
            ],
            'dao-hoa' => ['2026-12-01 18:00', 'dongta', false, [[220, 110, 150], [250, 200, 210]],
                'Đào Hoa đảo và nghệ thuật sống một mình',
                'Có những người cần cả một hòn đảo để nghe rõ tiếng lòng mình.',
                <<<'MD'
                Nhiều người nghĩ sống một mình là cô đơn. Tôi lại nghĩ đó là cơ hội để hiểu mình rõ hơn.

                Trong truyện, Hoàng Dược Sư ở trên đảo Đào Hoa với cầm, kỳ, thi, họa và cả một rừng hoa đào do chính tay ông trồng. Người đời gọi ông là quái nhân, nhưng ông chỉ sống đúng với con người mình.

                > Người hiểu ta thì bảo ta buồn, người không hiểu thì bảo ta muốn gì.

                Sống một mình không có nghĩa là xa lánh mọi người. Đó là biết **tự làm bạn với chính mình**, để khi gặp người khác, ta mang đến một tâm hồn đầy đặn hơn.
                MD,
            ],
        ];
    }
}
