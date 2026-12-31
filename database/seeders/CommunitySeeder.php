<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Book;
use App\Models\CommunityComment;
use App\Models\CommunityNotification;
use App\Models\CommunityPost;
use App\Models\CommunityPostImage;
use App\Models\CommunityTopic;
use App\Models\User;
use App\UserRole;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Local demo community: replaces every post, comment and notification with 51 fixed posts
 * (22/9–10/12/2026, plus Mai Anh Tú's post on 17/12/2026), so each seed gives the same feed.
 * Every seeded comment, reaction and follow also writes the notification the app itself would have sent.
 * A post's image is attached only when its file is on the community disk (it is not in git).
 */
final class CommunitySeeder extends Seeder
{
    public function run(): void
    {
        $passwordHash = config('seeding.demo_password_hash');
        if (! app()->environment('local', 'testing') || ! is_string($passwordHash) || $passwordHash === '') {
            return;
        }

        $userIds = [];
        foreach (self::members() as $index => [$username, $fullName, $birthDate]) {
            $user = User::query()->firstOrCreate(
                ['email' => "{$username}@example.test"],
                [
                    'full_name' => $fullName,
                    'username' => $username,
                    'username_normalized' => $username,
                    'birth_date' => $birthDate,
                    'phone_number' => '+84900000'.(101 + $index),
                    'password' => $passwordHash,
                ],
            );
            $user->email_verified_at = '2026-01-01 00:00:00';
            $user->role = UserRole::Reader;
            $user->save();
            $userIds[$username] = $user->getKey();
        }
        // The demo VIP account comes from UserSeeder, which must run first.
        $userIds['vipmember'] = User::query()->where('email', 'vip@example.test')->firstOrFail()->getKey();

        $topicIds = CommunityTopic::query()->pluck('id', 'slug');
        $bookIds = Book::query()->pluck('id', 'slug');

        DB::transaction(function () use ($userIds, $topicIds, $bookIds): void {
            CommunityNotification::query()->delete();
            // Cascades to comments, likes, saves, reposts, topic links and attached image rows.
            CommunityPost::query()->delete();
            DB::table('community_follows')->whereIn('follower_id', $userIds)->whereIn('followed_id', $userIds)->delete();

            foreach (self::follows() as [$time, $follower, $followed]) {
                $followedAt = Carbon::parse($time, 'Asia/Ho_Chi_Minh')->utc();
                DB::table('community_follows')->insert([
                    'follower_id' => $userIds[$follower],
                    'followed_id' => $userIds[$followed],
                    'created_at' => $followedAt,
                ]);
                self::notify($userIds[$followed], $userIds[$follower], 'follow', $followedAt);
            }

            foreach (self::posts() as $entry) {
                [$time, $author, $topics, $bookSlug, $body, $comments] = $entry;
                // timestampTz columns store the wall time as given, so Vietnam time must become UTC first.
                $publishedAt = Carbon::parse($time, 'Asia/Ho_Chi_Minh')->utc();
                $post = CommunityPost::query()->forceCreate([
                    'author_id' => $userIds[$author],
                    'book_id' => $bookSlug === null ? null : $bookIds[$bookSlug] ?? null,
                    'status' => 'published',
                    'visibility' => 'public',
                    'body' => $body,
                    'published_at' => $publishedAt,
                    'created_at' => $publishedAt,
                    'updated_at' => $publishedAt,
                ]);
                $post->topics()->attach($topicIds->only($topics)->values()->all());

                $imagePath = $entry[7] ?? null;
                if ($imagePath !== null && Storage::disk('community')->exists($imagePath)) {
                    CommunityPostImage::query()->create([
                        'owner_id' => $userIds[$author],
                        'post_id' => $post->getKey(),
                        'storage_disk' => 'community',
                        'storage_path' => $imagePath,
                        'mime_type' => Storage::disk('community')->mimeType($imagePath),
                        'size' => Storage::disk('community')->size($imagePath),
                        'sort_order' => 0,
                    ]);
                }

                $commentIds = [];
                $commentAuthors = [];
                foreach ($comments as $comment) {
                    [$minutesLater, $commenter, $text] = $comment;
                    $writtenAt = $publishedAt->copy()->addMinutes($minutesLater);
                    $commentId = CommunityComment::query()->forceCreate([
                        'post_id' => $post->getKey(),
                        'author_id' => $userIds[$commenter],
                        'parent_id' => isset($comment[3]) ? $commentIds[$comment[3]] : null,
                        'body' => $text,
                        'created_at' => $writtenAt,
                        'updated_at' => $writtenAt,
                    ])->getKey();
                    // Same rule as CommunityCommentController::store: a reply notifies the parent's author only.
                    isset($comment[3])
                        ? self::notify($commentAuthors[$comment[3]], $userIds[$commenter], 'reply', $writtenAt, $post->getKey(), $commentId)
                        : self::notify($userIds[$author], $userIds[$commenter], 'comment', $writtenAt, $post->getKey(), $commentId);
                    $commentIds[] = $commentId;
                    $commentAuthors[] = $userIds[$commenter];
                }

                foreach ($entry[6] ?? [] as $reaction) {
                    [$minutesLater, $reactor, $type] = $reaction;
                    $reactedAt = $publishedAt->copy()->addMinutes($minutesLater);
                    if ($type === 'comment_like') {
                        DB::table('community_comment_likes')->insert(['comment_id' => $commentIds[$reaction[3]], 'user_id' => $userIds[$reactor], 'created_at' => $reactedAt]);
                        self::notify($commentAuthors[$reaction[3]], $userIds[$reactor], 'comment_like', $reactedAt, $post->getKey(), $commentIds[$reaction[3]]);
                    } else {
                        DB::table($type === 'like' ? 'community_post_likes' : 'community_post_reposts')->insert(['post_id' => $post->getKey(), 'user_id' => $userIds[$reactor], 'created_at' => $reactedAt]);
                        self::notify($userIds[$author], $userIds[$reactor], $type === 'like' ? 'post_like' : 'repost', $reactedAt, $post->getKey());
                    }
                }
            }
        });
    }

    /**
     * Mirrors CommunityNotification::send with a fixed time; anything before 14/12 counts as already read.
     */
    private static function notify(int $recipientId, int $actorId, string $type, Carbon $at, ?int $postId = null, ?int $commentId = null): void
    {
        if ($recipientId === $actorId) {
            return;
        }

        CommunityNotification::query()->forceCreate([
            'recipient_id' => $recipientId,
            'actor_id' => $actorId,
            'type' => $type,
            'post_id' => $postId,
            'comment_id' => $commentId,
            'read_at' => $at->lt(Carbon::parse('2026-12-14', 'Asia/Ho_Chi_Minh')) ? $at->copy()->addHours(3) : null,
            'created_at' => $at,
        ]);
    }

    /**
     * @return list<array{string, string, string}> Vietnam time, follower, followed.
     */
    private static function follows(): array
    {
        return [
            ['2026-10-08 19:40', 'minhkhang', 'vipmember'],
            ['2026-10-20 21:05', 'dongta', 'vipmember'],
            ['2026-10-20 21:30', 'vipmember', 'dongta'],
            ['2026-10-26 17:05', 'quachgia', 'vipmember'],
            ['2026-11-02 17:20', 'taydoc', 'vipmember'],
            ['2026-11-13 14:10', 'baccai', 'vipmember'],
            ['2026-11-13 14:15', 'vipmember', 'baccai'],
            ['2026-11-14 22:30', 'maianhtu', 'vipmember'],
            ['2026-11-14 22:40', 'vipmember', 'maianhtu'],
            ['2026-12-14 20:15', 'thuha', 'vipmember'],
            ['2026-12-15 09:10', 'giahuy', 'vipmember'],
            ['2026-12-16 21:40', 'vipmember', 'taydoc'],
        ];
    }

    /**
     * @return list<array{string, string, string}> Username, full name, birth date.
     */
    private static function members(): array
    {
        return [
            ['maianhtu', 'Mai Anh Tú', '1985-03-12'],
            ['dongta', 'Đông Tà', '1979-08-20'],
            ['quachgia', 'Quách Gia', '1990-11-02'],
            ['taydoc', 'Tây Độc', '1978-05-15'],
            ['baccai', 'Bắc Cái', '1975-01-28'],
            ['thuha', 'Nguyễn Thu Hà', '1998-06-09'],
            ['minhkhang', 'Trần Minh Khang', '1996-09-23'],
            ['baongoc', 'Lê Bảo Ngọc', '2000-02-14'],
            ['giahuy', 'Phạm Gia Huy', '1997-12-01'],
            ['thanhtam', 'Võ Thanh Tâm', '1994-04-18'],
        ];
    }

    /**
     * Each comment is [minutes after the post, commenter, text] plus, for a reply, the index of the comment it answers.
     * Optional reactions are [minutes after the post, user, like|repost|comment_like] plus, for comment_like, the comment index.
     *
     * @return list<array{0: string, 1: string, 2: list<string>, 3: string|null, 4: string, 5: list<array{0: int, 1: string, 2: string, 3?: int}>, 6?: list<array{0: int, 1: string, 2: string, 3?: int}>, 7?: string}>
     */
    private static function posts(): array
    {
        return [
            ['2026-09-22 20:15', 'thuha', ['book-review'], 'truyen-kieu', 'Đọc lại Truyện Kiều lần thứ ba mà vẫn nổi da gà ở đoạn Kiều ở lầu Ngưng Bích. Hồi cấp 3 học chỉ thấy là bài phải thuộc, giờ mới thấm "Buồn trông cửa bể chiều hôm" nó buồn đến mức nào.', [
                [40, 'minhkhang', 'Đoạn đó tám câu "buồn trông" mà mỗi câu một nỗi, cụ Nguyễn Du đỉnh thật.'],
                [125, 'baongoc', 'Mình thì ám ảnh nhất đoạn Thúy Kiều trao duyên cho Thúy Vân 😢'],
            ]],
            ['2026-09-23 07:40', 'minhkhang', ['discussion'], null, 'Mọi người thường đọc sách vào lúc nào trong ngày? Mình chỉ đọc được buổi sáng sớm trước giờ đi làm, tối về là mắt díp lại rồi.', [
                [25, 'giahuy', 'Mình đọc trên xe buýt, 40 phút mỗi chiều là được hơn chục trang.'],
                [60, 'thanhtam', 'Tối trước khi ngủ, nhưng toàn ngủ quên với cuốn sách trên mặt 😅'],
                [75, 'minhkhang', 'Y chang mình hồi trước luôn, giờ phải chuyển sang đọc buổi sáng.', 1],
            ]],
            ['2026-09-24 21:05', 'quachgia', ['book-review'], 'tam-quoc-dien-nghia', 'Đọc Tam Quốc tới đoạn Gia Cát Lượng mượn tên bằng thuyền cỏ, phải công nhận La Quán Trung viết cảnh này cuốn thật. Nhưng nói thật, mưu sĩ giỏi đâu chỉ có mỗi Khổng Minh 😏', [
                [18, 'dongta', 'Lại tự khen mình gián tiếp đấy à kkk'],
                [33, 'quachgia', 'Đâu có, tôi khách quan thôi mà.', 0],
            ]],
            ['2026-09-26 12:30', 'baongoc', ['poetry'], 'quoc-am-thi-tap', '"Rồi hóng mát thuở ngày trường / Hòe lục đùn đùn tán rợp giương". Cuối tuần đọc lại thơ Nguyễn Trãi, thấy lòng nhẹ hẳn. Có ai cũng thích Quốc âm thi tập không?', [
                [50, 'thuha', 'Bài Cảnh ngày hè! Câu "Dân giàu đủ khắp đòi phương" là cả tấm lòng của cụ.'],
            ]],
            ['2026-09-27 22:10', 'giahuy', ['discussion'], null, 'Sách giấy hay ebook? Mình mới chuyển sang đọc ebook trên app vì tiện mang theo, nhưng vẫn nhớ mùi giấy ghê.', [
                [20, 'baccai', 'Lão ăn mày này đọc gì cũng được, miễn là có bình rượu bên cạnh.'],
                [45, 'baongoc', 'Ebook đọc ban đêm tiện, không phải bật đèn làm phiền người khác.'],
            ]],
            ['2026-09-29 19:45', 'thanhtam', ['book-review'], 'luc-van-tien', 'Lục Vân Tiên đọc lại vẫn thấy giản dị mà thấm. "Nhớ câu kiến nghĩa bất vi / Làm người thế ấy cũng phi anh hùng". Cụ Đồ Chiểu viết để dạy làm người hơn là để kể chuyện.', []],
            ['2026-09-30 06:55', 'taydoc', ['discussion'], null, 'Sáng sớm luyện công xong đọc vài trang sách. Ai bảo võ biền thì không đọc sách 😤', [
                [15, 'dongta', 'Đọc xuôi hay đọc ngược đó lão Độc?'],
                [22, 'taydoc', 'Đọc kiểu gì kệ ta!', 0],
                [60, 'baccai', 'Hai lão lại bắt đầu rồi đấy.'],
            ]],
            ['2026-10-02 20:20', 'maianhtu', ['discussion'], 'chinh-phu-ngam', 'Hôm nay chấm bài, gặp một em viết cảm nhận về Chinh phụ ngâm mà đọc xong tôi muốn cho thêm điểm vì sự chân thành. Văn hay không nhất thiết phải hoa mỹ.', [
                [30, 'thuha', 'Thầy có tâm quá ạ!'],
                [95, 'quachgia', 'Cho thêm điểm mà vẫn chấm gắt như mọi khi thì chịu 😂'],
            ]],
            ['2026-10-03 23:15', 'dongta', ['poetry'], null, 'Đêm trăng thổi tiêu một mình trên đảo, chợt nhớ câu "Đầu giường ánh trăng rọi, ngỡ mặt đất phủ sương". Thơ Lý Bạch đọc lúc khuya đúng là hợp.', [
                [40, 'baongoc', 'Bài Tĩnh dạ tứ, ngắn vậy mà nhớ nhà da diết.'],
            ]],
            ['2026-10-05 10:05', 'baongoc', ['book-review'], 'hong-lau-mong-tap-1', 'Hồng Lâu Mộng tập 1 nhân vật nhiều quá trời, mình phải vẽ sơ đồ Giả phủ ra giấy mới theo kịp. Ai đọc rồi có mẹo gì không?', [
                [35, 'giahuy', 'Cứ bám theo Bảo Ngọc với Đại Ngọc trước, mấy nhánh khác đọc dần sẽ nhớ.'],
                [80, 'thanhtam', 'Mình cũng vẽ sơ đồ, dán ngay trang đầu luôn 😂'],
            ]],
            ['2026-10-06 21:40', 'baccai', ['discussion'], null, 'Hỏi thật mọi người: đọc truyện gặp đoạn ăn uống có thấy đói không? Lão vừa đọc cảnh đãi tiệc trong Hồng Lâu Mộng mà bụng réo ầm ầm.', [
                [10, 'quachgia', 'Đọc Thủy Hử còn đói hơn, toàn uống rượu ăn thịt.'],
                [28, 'taydoc', 'Lão ăn mày thì lúc nào chẳng đói.'],
            ]],
            ['2026-10-08 18:30', 'vipmember', ['book-review'], 'hoang-le-nhat-thong-chi', 'Hoàng Lê nhất thống chí đoạn vua Quang Trung đại phá quân Thanh đọc mà sướng. Ngô gia văn phái tả trận Ngọc Hồi nhanh, gọn, đầy khí thế. Dã sử mình đọc nhiều mà cuốn này vẫn là số một.', [
                [22, 'quachgia', 'Hành quân thần tốc, cho quân ăn Tết trước rồi mới đánh, mưu ấy người thường không nghĩ ra.'],
                [55, 'thuha', 'Hồi đi học đây là phần mình thích nhất trong sách văn.'],
                [70, 'vipmember', 'Chuẩn luôn huynh, đoạn hẹn mùng 7 vào Thăng Long ăn Tết em đọc mấy lần vẫn phục.', 0],
            ], [
                [15, 'minhkhang', 'like'],
                [24, 'quachgia', 'like'],
                [58, 'thuha', 'like'],
                [75, 'quachgia', 'comment_like', 2],
                [130, 'minhkhang', 'repost'],
            ]],
            ['2026-10-09 07:15', 'thuha', ['discussion'], null, 'Có ai đặt mục tiêu đọc bao nhiêu cuốn trong năm nay không? Mình đặt 24 cuốn mà mới được 15, còn chưa tới 3 tháng nữa 😵', [
                [30, 'giahuy', 'Mình đặt 12 cuốn mà mới được 7, đừng lo 😂'],
                [52, 'maianhtu', 'Đọc ít mà thấm còn hơn đọc nhiều mà quên, cứ thong thả.'],
            ]],
            ['2026-10-11 15:50', 'giahuy', ['book-review'], 'tay-du-ky', 'Tây Du Ký bản đầy đủ khác phim nhiều thật. Tôn Ngộ Không trong sách láu cá và ngang tàng hơn, còn Trư Bát Giới thì... vẫn y như phim 🐷', [
                [20, 'baccai', 'Bát Giới là người hiểu đời nhất đoàn, ăn được ngủ được là tiên.'],
                [40, 'baongoc', 'Đọc sách mới thấy Đường Tăng cũng nhiều lúc nóng tính lắm.'],
            ]],
            ['2026-10-12 22:35', 'quachgia', ['discussion'], null, 'Đọc sử mới thấy nhiều khi thắng thua không nằm ở quân nhiều hay ít, mà ở người cầm quân có biết lúc nào nên dừng hay không.', []],
            ['2026-10-14 20:00', 'thanhtam', ['poetry'], 'cung-oan-ngam-khuc', '"Trải vách quế gió vàng hiu hắt / Mảnh vũ y lạnh ngắt như đồng". Cung oán ngâm khúc chữ đẹp mà buồn, phải đọc chậm từng câu mới thấy hết cái tài của Nguyễn Gia Thiều.', [
                [45, 'baongoc', 'Ngôn từ trong Cung oán đúng là trau chuốt nhất nhì văn học trung đại.'],
                [120, 'minhkhang', 'Đọc khó nhưng càng đọc càng nghiện.'],
            ]],
            ['2026-10-15 12:10', 'taydoc', ['book-review'], 'thuy-hu', 'Thủy Hử 108 vị anh hùng mà nhớ được tên chắc 20. Võ Tòng đả hổ vẫn là đoạn ta thích nhất, đánh tay không mới là bản lĩnh.', [
                [25, 'dongta', 'Lão chỉ thích đoạn nào có đánh nhau thôi.'],
                [31, 'taydoc', 'Chứ đọc truyện để làm gì?', 0],
            ]],
            ['2026-10-17 21:25', 'baongoc', ['discussion'], null, 'Mình hay ghi chú bên lề sách bằng bút chì. Mọi người có ghi chú không, hay giữ sách thật sạch?', [
                [40, 'thuha', 'Mình dán giấy note màu, không dám viết thẳng lên sách.'],
                [70, 'maianhtu', 'Ghi chú bên lề là cách tốt nhất để trò chuyện với tác giả.'],
                [95, 'baongoc', 'Câu này của thầy hay quá, cho em xin mượn nhé 😄', 1],
            ]],
            ['2026-10-18 09:45', 'maianhtu', ['book-review'], 'vu-trung-tuy-but', 'Vũ trung tùy bút của Phạm Đình Hổ là kiểu sách mỗi ngày đọc một mẩu rất hợp. Chuyện phong tục, chuyện trà, chuyện thi cử thời xưa; đọc mới thấy người xưa cũng than thi cử khổ y như bây giờ.', [
                [35, 'quachgia', 'Thi cử xưa nay vẫn là nỗi ám ảnh của sĩ tử.'],
                [60, 'thanhtam', 'Đoạn nói về thú uống trà mình đọc đi đọc lại.'],
            ]],
            ['2026-10-20 19:05', 'dongta', ['discussion'], null, 'Ai bảo Đông Tà tính khí quái gở chứ ta thấy mình rất hiền. Chỉ là không ưa lễ giáo rườm rà thôi.', [
                [12, 'taydoc', 'Hiền?? 🤨'],
                [20, 'baccai', 'Lão Tà mà hiền thì lão ăn mày này là hoàng đế.'],
            ]],
            ['2026-10-21 23:30', 'thuha', ['poetry'], 'chinh-phu-ngam', '"Ngòi đầu cầu nước trong như lọc / Đường bên cầu cỏ mọc còn non". Đọc Chinh phụ ngâm lúc nửa đêm mà thương người chinh phụ quá.', [
                [30, 'baongoc', 'Bản diễn Nôm hay đến mức nhiều người tưởng là nguyên tác luôn.'],
            ]],
            ['2026-10-23 06:40', 'minhkhang', ['discussion'], null, 'Mới phát hiện app có sách nói, sáng nay vừa chạy bộ vừa nghe được mấy chương. Tiện ghê, ai có cuốn nào nghe hay giới thiệu mình với.', [
                [45, 'giahuy', 'Nghe Tam Quốc đi, giọng kể cuốn lắm.'],
            ]],
            ['2026-10-24 20:50', 'baccai', ['discussion'], null, 'Sáng ra ngồi đầu ngõ đọc sách, mấy đứa nhỏ đi ngang hỏi "ông ăn mày cũng đọc sách à". Lão cười bảo: đọc sách đâu cần áo đẹp.', [
                [30, 'thuha', 'Câu cuối hay quá bác ơi 👏'],
                [50, 'dongta', 'Lão Cái hôm nay triết lý ghê.'],
            ]],
            ['2026-10-26 14:20', 'vipmember', ['book-review'], 'dai-viet-su-ky-toan-thu', 'Đại Việt sử ký toàn thư dày thật, nhưng đọc từng triều một thì không đáng sợ như mình tưởng. Đang tới đời Trần, đoạn ba lần đánh Nguyên Mông đọc tự hào lắm.', [
                [40, 'quachgia', 'Hưng Đạo Vương là bậc thầy dụng binh, đọc phần đó học được nhiều.'],
                [75, 'minhkhang', 'Bạn đọc bản VIP đúng không? Có đáng không?'],
                [90, 'vipmember', 'Đáng nha, mới đọc tới đời Trần thôi mà mình thấy đáng tiền rồi.', 1],
                [140, 'baccai', 'Sử dày thế này mà không có bình rượu bên cạnh thì lão đọc không nổi 🍶'],
                [152, 'vipmember', 'Bác cứ mỗi tối đọc một đời vua, như nhắm rượu từ từ ấy ạ 😄', 3],
            ], [
                [42, 'quachgia', 'like'],
                [80, 'minhkhang', 'like'],
                [96, 'minhkhang', 'comment_like', 2],
                [160, 'baccai', 'comment_like', 4],
                [165, 'baccai', 'like'],
                [300, 'quachgia', 'repost'],
            ]],
            ['2026-10-27 21:15', 'thanhtam', ['discussion'], null, 'Có ai mua sách nhiều hơn đọc không 😅 Tủ sách nhà mình chắc phải 30 cuốn còn nguyên seal.', [
                [20, 'baongoc', 'Gọi tên mình đi 🙋‍♀️'],
                [35, 'minhkhang', 'Người Nhật có hẳn một từ cho cái này: tsundoku.'],
            ]],
            ['2026-10-29 19:35', 'quachgia', ['book-review'], 'tam-quoc-dien-nghia', 'Đọc Tam Quốc lần hai, lần này để ý tới các mưu sĩ bên Tào Tháo nhiều hơn. Bên đó nhân tài đâu có thiếu, chỉ là văn chương ưu ái nhà Thục hơn thôi.', [
                [30, 'taydoc', 'Lại tự khen nữa 🙄'],
                [45, 'thuha', 'Đồng ý, sách viết theo lối tôn Lưu biếm Tào mà.'],
            ]],
            ['2026-10-30 08:25', 'maianhtu', ['discussion'], null, 'Mẹo nhỏ cho các em đang ôn thi văn: đọc tác phẩm gốc trước, đọc văn mẫu sau. Đọc văn mẫu trước thì mình chỉ nhìn tác phẩm bằng mắt người khác thôi.', [
                [25, 'giahuy', 'Ước gì hồi đi học có thầy nói câu này.'],
                [80, 'quachgia', 'Lời thật mất lòng nhưng đúng.'],
            ]],
            ['2026-11-01 22:05', 'baongoc', ['poetry'], null, 'Mưa đầu đông, pha ấm trà, đọc vài bài thơ Đường. Ai có bài nào hợp trời mưa không, gợi ý mình với 🍵', [
                [40, 'dongta', '"Phong Kiều dạ bạc" đọc đêm mưa cũng hợp lắm.'],
                [60, 'thanhtam', 'Bài "Thanh minh" của Đỗ Mục đi, câu đầu là mưa lất phất luôn.'],
            ]],
            ['2026-11-02 16:40', 'taydoc', ['discussion'], null, 'Ai có cuốn nào về y thuật cổ hay độc dược thì giới thiệu ta với. Hỏi để... nghiên cứu thôi.', [
                [10, 'dongta', 'Hỏi câu này là biết ai rồi.'],
                [18, 'quachgia', 'Báo cáo admin, có người đáng ngờ 😂'],
                [30, 'vipmember', 'Vũ trung tùy bút có mấy đoạn chép chuyện thuốc men thời xưa đó tiền bối, nhưng đọc để biết thôi nha 😅'],
                [41, 'taydoc', 'Tiểu tử này biết điều, ta thích.', 2],
            ], [
                [43, 'taydoc', 'comment_like', 2],
            ]],
            ['2026-11-04 20:30', 'dongta', ['book-review'], 'hong-lau-mong-tap-1', 'Lâm Đại Ngọc chôn hoa làm thơ, đọc mà xót. Người tài hoa thường đa sầu, trong sách hay ngoài đời cũng vậy.', [
                [55, 'baongoc', 'Táng hoa từ là đoạn mình thích nhất cả tập 1.'],
            ]],
            ['2026-11-05 11:55', 'minhkhang', ['discussion'], null, 'Mọi người đọc sách có nghe nhạc không? Mình phải mở nhạc không lời mới đọc vào được, nhạc có lời là lạc nhịp liền.', [
                [30, 'thuha', 'Mình thích tiếng mưa hoặc tiếng ồn quán cà phê.'],
            ]],
            ['2026-11-07 21:10', 'thuha', ['book-review'], 'quoc-am-thi-tap', 'Quốc âm thi tập là tập thơ Nôm sớm nhất còn giữ được tới nay. Đọc mới thấy tiếng Việt từ thế kỷ 15 đã đẹp như vậy rồi.', [
                [45, 'maianhtu', 'Chính xác. Nguyễn Trãi là người đặt nền móng cho thơ Nôm.'],
                [90, 'baongoc', 'Cảm ơn bài viết, mình mới biết thêm điều này.'],
            ]],
            ['2026-11-08 07:30', 'giahuy', ['discussion'], null, 'Sáng thứ bảy, quán cà phê, một cuốn sách và không có thông báo điện thoại. Đó là định nghĩa hạnh phúc của mình ☕', [
                [30, 'baccai', 'Thêm bình rượu nữa là đủ.'],
            ]],
            ['2026-11-10 19:20', 'baccai', ['book-review'], 'thuy-hu', 'Đọc Thủy Hử thấy anh em Lương Sơn uống rượu bằng bát to mà thèm. Nhưng tới đoạn cuối thì buồn, tụ nghĩa bao nhiêu rồi cũng tan.', [
                [40, 'taydoc', 'Kết Thủy Hử đúng là buồn thật.'],
                [65, 'minhkhang', 'Đoạn chiêu an là đoạn mình tiếc nhất.'],
            ]],
            ['2026-11-11 23:05', 'thanhtam', ['discussion'], null, 'Đọc xong một cuốn hay mà không có ai để bàn luận thấy cô đơn ghê. May mà có nhóm mình ở đây 🥹', [
                [25, 'thuha', 'Cứ lên đây kể, cả nhà nghe hết ❤️'],
            ]],
            ['2026-11-13 12:45', 'vipmember', ['discussion'], null, 'Mới đọc lại Truyền kỳ mạn lục của Nguyễn Dữ. "Chuyện người con gái Nam Xương" đọc lần nào cũng nghẹn ở đoạn cái bóng trên vách. Ai mê truyện truyền kỳ, thần tiên ma quỷ thời xưa thì gợi ý mình thêm vài cuốn với.', [
                [14, 'dongta', 'Đọc Lĩnh Nam chích quái đi, toàn chuyện thần tiên đất Việt, hợp gu tiểu hữu đấy.'],
                [25, 'taydoc', 'Ma quỷ thì ta không sợ, chỉ sợ nửa đêm gặp lão Tà thổi tiêu.', 0],
                [33, 'vipmember', 'Đa tạ tiền bối, tối nay em tìm đọc liền.', 0],
                [48, 'baccai', 'Lão ăn mày ngủ miếu hoang mấy chục năm, chuyện ma kể ba ngày không hết 👻'],
                [61, 'vipmember', 'Bác kể đi bác, cả nhóm đang hóng 😆', 3],
                [69, 'baccai', 'Muốn nghe thì mang rượu tới đây.', 4],
            ], [
                [10, 'thuha', 'like'],
                [16, 'dongta', 'like'],
                [27, 'taydoc', 'like'],
                [36, 'dongta', 'comment_like', 2],
                [52, 'baccai', 'like'],
                [64, 'baccai', 'comment_like', 4],
                [90, 'baongoc', 'like'],
                [120, 'dongta', 'repost'],
            ]],
            ['2026-11-14 20:40', 'maianhtu', ['book-review'], 'truyen-kieu', 'Chấm xong chồng bài về Truyện Kiều, rút ra một điều: học sinh rất thích Từ Hải. Có lẽ ai cũng mong có một người đến giải thoát cho số phận mình.', [
                [20, 'thuha', 'Từ Hải là nhân vật được yêu thích nhất mà!'],
                [45, 'dongta', 'Đại trượng phu "đội trời đạp đất", ai mà chẳng mê.'],
                [70, 'vipmember', 'Với em, Từ Hải đúng là anh hùng truyền kỳ bước ra từ trang sách: đến như gió, đi cũng như gió.'],
                [85, 'maianhtu', 'Nhận xét có chiều sâu đấy.', 2],
            ], [
                [72, 'dongta', 'comment_like', 2],
                [86, 'maianhtu', 'comment_like', 2],
            ]],
            ['2026-11-16 09:10', 'baongoc', ['discussion'], null, 'Mọi người thích bìa sách tối giản hay bìa nhiều họa tiết? Mình hay bị "lừa" mua sách vì bìa đẹp 😂', [
                [30, 'giahuy', 'Bìa đẹp thì mua trước đọc sau, chân lý.'],
                [60, 'thanhtam', 'Mình mê bìa họa tiết cổ, kiểu tranh thủy mặc.'],
            ]],
            ['2026-11-17 21:55', 'dongta', ['poetry'], null, 'Ngũ hành bát quái, cầm kỳ thi họa, ta học đủ cả. Nhưng làm thơ vẫn là khó nhất: chữ thì ít mà ý phải nhiều.', [
                [35, 'quachgia', 'Lão Tà khiêm tốn, hiếm thấy.'],
                [50, 'baccai', 'Làm thơ khó hơn bày trận hoa đào à?'],
            ]],
            ['2026-11-19 18:15', 'giahuy', ['book-review'], 'luc-van-tien', 'Lục Vân Tiên đọc nhanh, vần dễ nhớ, đúng kiểu truyện kể cho cả làng nghe ngày xưa. Ông Ngư, ông Tiều đáng yêu thật sự.', [
                [40, 'thanhtam', 'Đoạn ông Ngư cứu Vân Tiên mình thích nhất.'],
            ]],
            ['2026-11-20 22:20', 'taydoc', ['discussion'], null, 'Đêm nay trăng tròn, ra núi luyện công, mang theo cuốn sách đọc lúc nghỉ. Ai thức khuya đọc sách thì điểm danh đi.', [
                [15, 'minhkhang', 'Điểm danh, 11 giờ đêm vẫn đang đọc Hoàng Lê 🙋'],
                [25, 'thuha', 'Có mình, chưa ngủ được.'],
            ]],
            ['2026-11-22 15:05', 'thuha', ['discussion'], null, 'Mình mới làm một góc đọc sách nhỏ ở ban công: một cái ghế, đèn vàng, kệ sách mini. Giờ cuối tuần chỉ muốn ở nhà 🪴', [
                [30, 'baongoc', 'Nghe thôi đã thấy chill rồi!'],
                [55, 'maianhtu', 'Một góc đọc sách đáng giá hơn nhiều món đồ đắt tiền.'],
            ]],
            ['2026-11-24 20:10', 'minhkhang', ['book-review'], 'chinh-phu-ngam', 'Chinh phụ ngâm không chỉ là nỗi nhớ chồng, mà còn là tiếng nói phản đối chiến tranh rất rõ. Lớn rồi đọc lại mới thấy.', [
                [50, 'quachgia', 'Cuộc chiến nào cũng có người ở lại chờ đợi.'],
            ]],
            ['2026-11-25 07:50', 'baccai', ['discussion'], null, 'Lão hỏi thật, sao sách hay toàn được viết lúc tác giả nghèo khổ nhỉ? Hay là no quá thì không viết được 🤔', [
                [20, 'dongta', 'Vậy lão đáng lẽ phải viết xong cả bộ trường thiên rồi.'],
                [28, 'baccai', 'Lão Tà hôm nay muốn ăn đòn.', 0],
            ]],
            ['2026-11-27 21:30', 'thanhtam', ['book-review'], 'tay-du-ky', 'Tây Du Ký đọc lúc lớn thấy giống một hành trình tu tâm: 81 kiếp nạn cũng là 81 lần vượt qua chính mình.', [
                [35, 'giahuy', 'Cách nhìn này hay quá!'],
                [70, 'baongoc', 'Đúng là mỗi tuổi đọc lại sẽ thấy một tầng nghĩa khác.'],
            ]],
            ['2026-11-28 13:35', 'quachgia', ['discussion'], null, 'Gửi ai đang lười đọc: không cần đọc nhiều, mỗi ngày 10 trang, một năm cũng được chục cuốn. Mưu lớn bắt đầu từ việc nhỏ.', [
                [30, 'thanhtam', 'Ghi nhận, mai bắt đầu 💪'],
                [45, 'taydoc', 'Mai rồi lại mai...', 0],
            ]],
            ['2026-11-30 22:45', 'baongoc', ['book-review'], 'cung-oan-ngam-khuc', 'Đọc xong Cung oán ngâm khúc, điều đọng lại nhất là nỗi cô đơn tột cùng của người cung nữ. Buồn, nhưng rất đáng đọc.', [
                [40, 'thuha', 'Đọc xong phải nghe một bài nhạc vui để cân bằng lại 😂'],
            ]],
            ['2026-12-02 19:25', 'maianhtu', ['discussion'], null, 'Sắp tới mùa chấm thi cuối kỳ rồi. Các em nhớ: viết đúng ý trước, viết hay sau. Tôi chấm kỹ lắm đấy 😌', [
                [20, 'giahuy', 'Nghe thôi đã thấy run.'],
                [40, 'quachgia', 'Thầy chấm kỹ là có thật, ai từng thi rồi mới biết.'],
            ]],
            ['2026-12-06 20:55', 'dongta', ['discussion'], null, 'Đảo Đào Hoa mùa này hoa nở đẹp, ngồi dưới gốc đào đọc sách, gió thổi cánh hoa rơi đầy trang giấy. Ai muốn ghé chơi thì nhớ đừng đi lạc trong trận đồ.', [
                [25, 'taydoc', 'Lần trước ta lạc trong đó ba ngày đấy.'],
                [40, 'baccai', 'Có rượu thì lão ghé.'],
                [55, 'vipmember', 'Tết này em xin phép ghé đảo ngắm hoa đào, tiền bối cho em xin bản đồ trận pháp nhé 🌸'],
                [63, 'dongta', 'Bản đồ thì không có, tự tìm được đường vào mới là cái thú.', 2],
                [70, 'taydoc', 'Đừng nghe lão, ta lạc trong đó ba ngày rồi đấy.', 2],
            ], [
                [58, 'dongta', 'comment_like', 2],
            ]],
            ['2026-12-10 21:35', 'giahuy', ['discussion'], null, 'Sắp hết năm, tổng kết chút: mình đọc được 14 cuốn, nhiều nhất từ trước tới giờ. Cảm ơn cả nhóm vì những gợi ý hay! Năm sau mục tiêu 20 cuốn 📚', [
                [30, 'thuha', 'Chúc mừng bạn nha! 🎉'],
                [60, 'minhkhang', 'Năm sau cùng nhau đọc nhiều hơn nữa.'],
                [85, 'maianhtu', 'Đọc 14 cuốn mà nhớ được ý chính cả 14 là giỏi rồi.'],
            ]],
            ['2026-12-17 08:45', 'maianhtu', ['discussion'], null, 'Quan chấm thi mà có tâm như tôi, khéo cả triều đình còn mỗi nhà vua đi làm.', [
                [12, 'dongta', 'Huynh đài thật là gắt quá gắt quá đó hả kkk'],
                [20, 'quachgia', 'Nát !'],
                [31, 'taydoc', 'Lão Tà cười cái gì, có giỏi thì lên Hoa Sơn solo với ta một trận!', 0],
                [38, 'baccai', 'Solo thì tính lão ăn mày này một suất. Ai thua bao rượu cả nhóm nhé 🍶', 0],
                [52, 'vipmember', 'Thầy ơi thầy nương tay, kỳ này em còn muốn qua môn 🙏'],
                [60, 'maianhtu', 'Qua hay không là do bài, không phải do tôi 😌', 4],
            ], [
                [15, 'dongta', 'like'],
                [22, 'quachgia', 'like'],
                [53, 'vipmember', 'like'],
                [61, 'maianhtu', 'comment_like', 4],
            ], 'images/demo/mai-anh-tu-quan-cham-thi.png'],
        ];
    }
}
