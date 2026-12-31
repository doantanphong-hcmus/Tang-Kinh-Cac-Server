<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Book;
use App\Models\Genre;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Chinese, Korean and Japanese texts for the demo catalog. Proper names (titles, authors, keywords) are never translated.
 * Run after CatalogSeeder and ImportedCatalogSeeder; Vietnamese stays in the books' and genres' own columns.
 */
final class CatalogTranslationSeeder extends Seeder
{
    private const array GENRES = [
        'lich-su' => ['zh' => ['name' => '历史'], 'ko' => ['name' => '역사'], 'ja' => ['name' => '歴史']],
        'tho' => ['zh' => ['name' => '诗歌'], 'ko' => ['name' => '시'], 'ja' => ['name' => '詩']],
        'truyen-tho' => ['zh' => ['name' => '叙事诗'], 'ko' => ['name' => '서사시'], 'ja' => ['name' => '物語詩']],
        'tuy-but' => ['zh' => ['name' => '随笔'], 'ko' => ['name' => '수필'], 'ja' => ['name' => '随筆']],
        'van-hoc-co-dien' => ['zh' => ['name' => '古典文学'], 'ko' => ['name' => '고전 문학'], 'ja' => ['name' => '古典文学']],
        'tieu-thuyet-co-dien' => ['zh' => ['name' => '古典小说'], 'ko' => ['name' => '고전 소설'], 'ja' => ['name' => '古典小説']],
    ];

    private const array BOOKS = [
        'truyen-kieu' => [
            'zh' => [
                'original_language' => '越南语（喃字）',
                'publication_period' => '19世纪初',
                'structure' => '六八体诗，共3254句',
                'historical_setting' => '一个虚构的封建社会，儒家礼教与家庭义务主宰着人的命运。',
                'synopsis' => '才貌双全的翠翘卖身赎父，此后历经十五年的漂泊、离散与苦难。',
            ],
            'ko' => [
                'original_language' => '베트남어(쯔놈)',
                'publication_period' => '19세기 초',
                'structure' => '육팔체 시 3,254구',
                'historical_setting' => '유교 예법과 가족의 의무가 사람의 운명을 좌우하는 가상의 봉건 사회.',
                'synopsis' => '재색을 겸비한 투이끼에우는 아버지를 구하려 몸을 팔고, 이후 십오 년 동안 떠돌며 이별과 고통을 겪는다.',
            ],
            'ja' => [
                'original_language' => 'ベトナム語（チュノム）',
                'publication_period' => '19世紀初頭',
                'structure' => '六八体の詩、全3,254句',
                'historical_setting' => '儒教の礼教と家族への義務が人の運命を左右する、架空の封建社会。',
                'synopsis' => '才色兼備の娘トゥイ・キエウは父を救うため身を売り、その後十五年にわたる流浪と別離、苦難を経験する。',
            ],
        ],
        'luc-van-tien' => [
            'zh' => [
                'original_language' => '越南语（喃字）',
                'publication_period' => '19世纪中叶',
                'structure' => '六八体叙事诗',
                'historical_setting' => '一个崇尚道义与侠义的世界，灵感源自越南传统社会。',
                'synopsis' => '书生陆云仙历经重重考验，始终保持勇敢、忠孝、重恩义与正直之心。',
            ],
            'ko' => [
                'original_language' => '베트남어(쯔놈)',
                'publication_period' => '19세기 중반',
                'structure' => '육팔체 서사시',
                'historical_setting' => '전통 베트남 사회에서 영감을 받은, 도리와 의협의 세계.',
                'synopsis' => '서생 룩번띠엔은 숱한 시련을 겪으면서도 용기와 충효, 은의, 정직함을 끝까지 지킨다.',
            ],
            'ja' => [
                'original_language' => 'ベトナム語（チュノム）',
                'publication_period' => '19世紀半ば',
                'structure' => '六八体の物語詩',
                'historical_setting' => '伝統的なベトナム社会に着想を得た、道義と義侠の世界。',
                'synopsis' => '書生ルック・ヴァン・ティエンは数々の試練を経ても、勇気と忠孝、恩義、そして正直さを貫き通す。',
            ],
        ],
        'chinh-phu-ngam' => [
            'zh' => [
                'original_language' => '汉文',
                'publication_period' => '18世纪',
                'structure' => '抒情吟曲',
                'historical_setting' => '战乱连年，青壮男子不得不离家从军。',
                'synopsis' => '丈夫出征后妻子的心声：思念、忧虑、望穿秋水的等待，以及战争迫使人们付出的代价。',
            ],
            'ko' => [
                'original_language' => '한문',
                'publication_period' => '18세기',
                'structure' => '서정 음곡',
                'historical_setting' => '전쟁이 끊이지 않아 젊은 남자들이 집을 떠나 전장에 나가야 했던 시대.',
                'synopsis' => '남편을 전장에 보낸 아내의 마음: 그리움과 불안, 지친 기다림, 그리고 전쟁이 사람들에게 치르게 하는 대가.',
            ],
            'ja' => [
                'original_language' => '漢文',
                'publication_period' => '18世紀',
                'structure' => '叙情的な吟曲',
                'historical_setting' => '戦乱が絶えず、若い男たちが家を離れて戦に赴かねばならなかった時代。',
                'synopsis' => '夫を戦場に送り出した妻の心情。恋しさと不安、待ちわびる日々、そして戦争が人に強いる代償。',
            ],
        ],
        'cung-oan-ngam-khuc' => [
            'zh' => [
                'original_language' => '越南语（喃字）',
                'publication_period' => '18世纪',
                'structure' => '双七六八体吟曲',
                'historical_setting' => '封建时代封闭的宫廷与后宫。',
                'synopsis' => '被君王冷落的宫女的哀叹：忧愁、幻灭，以及对命运的叩问。',
            ],
            'ko' => [
                'original_language' => '베트남어(쯔놈)',
                'publication_period' => '18세기',
                'structure' => '쌍칠육팔체 음곡',
                'historical_setting' => '봉건 시대의 폐쇄된 궁정과 후궁.',
                'synopsis' => '왕에게 버림받은 궁녀의 탄식: 슬픔과 환멸, 그리고 운명에 대한 물음.',
            ],
            'ja' => [
                'original_language' => 'ベトナム語（チュノム）',
                'publication_period' => '18世紀',
                'structure' => '双七六八体の吟曲',
                'historical_setting' => '封建時代の閉ざされた宮廷と後宮。',
                'synopsis' => '王に見捨てられた宮女の嘆き。憂い、幻滅、そして運命への問い。',
            ],
        ],
        'quoc-am-thi-tap' => [
            'zh' => [
                'original_language' => '越南语（喃字）',
                'publication_period' => '15世纪',
                'structure' => '以喃字写成的诗集',
                'historical_setting' => '后黎朝初期，国家重获独立之后。',
                'synopsis' => '一部喃字诗集，思索自然、国事、日常生活与仁义之心。',
            ],
            'ko' => [
                'original_language' => '베트남어(쯔놈)',
                'publication_period' => '15세기',
                'structure' => '쯔놈으로 쓴 시집',
                'historical_setting' => '나라가 독립을 되찾은 뒤의 레 왕조 초기.',
                'synopsis' => '자연과 나랏일, 일상의 삶, 그리고 인의의 마음을 성찰하는 쯔놈 시집.',
            ],
            'ja' => [
                'original_language' => 'ベトナム語（チュノム）',
                'publication_period' => '15世紀',
                'structure' => 'チュノムで書かれた詩集',
                'historical_setting' => '国が独立を取り戻した後の黎朝初期。',
                'synopsis' => '自然、国事、日々の暮らし、そして仁義の心を思索するチュノムの詩集。',
            ],
        ],
        'vu-trung-tuy-but' => [
            'zh' => [
                'original_language' => '汉文',
                'publication_period' => '19世纪初',
                'structure' => '由短篇札记组成的随笔集',
                'historical_setting' => '黎郑秩序衰落时期的北河地区。',
                'synopsis' => '作者关于风俗、人物、学术以及当时社会变迁的札记。',
            ],
            'ko' => [
                'original_language' => '한문',
                'publication_period' => '19세기 초',
                'structure' => '짧은 기록들로 이루어진 수필집',
                'historical_setting' => '레–찐 체제가 쇠퇴하던 시기의 북하 지방.',
                'synopsis' => '풍속과 사람, 학문, 그리고 당대 사회의 변화에 대한 저자의 기록.',
            ],
            'ja' => [
                'original_language' => '漢文',
                'publication_period' => '19世紀初頭',
                'structure' => '短い記録からなる随筆集',
                'historical_setting' => '黎・鄭体制が衰退した時代の北河地方。',
                'synopsis' => '風俗、人々、学問、そして当時の社会の移り変わりについての著者の記録。',
            ],
        ],
        'hoang-le-nhat-thong-chi' => [
            'zh' => [
                'original_language' => '汉文',
                'publication_period' => '18世纪末至19世纪初',
                'structure' => '章回体历史小说，共17回',
                'historical_setting' => '黎郑政权的崩溃与西山运动的兴起。',
                'synopsis' => '描绘后黎朝末年乱世及缔造这些变局之人的历史画卷，其中以光中帝最为突出。',
            ],
            'ko' => [
                'original_language' => '한문',
                'publication_period' => '18세기 말~19세기 초',
                'structure' => '장회체 역사 소설, 전 17회',
                'historical_setting' => '레–찐 정권의 붕괴와 떠이선 운동의 부상.',
                'synopsis' => '레 왕조 말기의 난세와 그 격변을 만든 인물들, 특히 꽝쭝 황제를 그린 역사의 화폭.',
            ],
            'ja' => [
                'original_language' => '漢文',
                'publication_period' => '18世紀末～19世紀初頭',
                'structure' => '章回体の歴史小説、全17回',
                'historical_setting' => '黎・鄭政権の崩壊と西山運動の台頭。',
                'synopsis' => '黎朝末期の乱世と、その激動を生んだ人々、とりわけ光中帝を描いた歴史絵巻。',
            ],
        ],
        'dai-viet-su-ky-toan-thu' => [
            'zh' => [
                'original_language' => '汉文',
                'publication_period' => '15世纪',
                'structure' => '编年体史书，按朝代与年号记载',
                'historical_setting' => '从传说时代到历代王朝的越南历史。',
                'synopsis' => '奠基性的国史，记载历史事件、历代君王与治国之道。',
            ],
            'ko' => [
                'original_language' => '한문',
                'publication_period' => '15세기',
                'structure' => '왕조와 연호별로 기록한 편년체 사서',
                'historical_setting' => '전설 시대부터 이어진 여러 왕조에 이르는 베트남의 역사.',
                'synopsis' => '사건과 역대 왕들, 그리고 나라를 다스리는 교훈을 기록한 기초적인 국사.',
            ],
            'ja' => [
                'original_language' => '漢文',
                'publication_period' => '15世紀',
                'structure' => '王朝と年号ごとに記した編年体の史書',
                'historical_setting' => '伝説の時代から歴代王朝に至るベトナムの歴史。',
                'synopsis' => '出来事、歴代の王、そして治国の教訓を記した基礎的な国史。',
            ],
        ],
        'hong-lau-mong-tap-1' => [
            'zh' => ['original_language' => '汉语', 'synopsis' => '在一个显赫大家族的兴衰之中，贾宝玉与林黛玉的悲剧爱情。'],
            'ko' => ['original_language' => '중국어', 'synopsis' => '권세 있는 대가문의 흥망성쇠 속에서 펼쳐지는 가보옥과 임대옥의 비극적인 사랑.'],
            'ja' => ['original_language' => '中国語', 'synopsis' => '権勢ある名家の栄枯盛衰の中で描かれる、賈宝玉と林黛玉の悲恋。'],
        ],
        'tam-quoc-dien-nghia' => [
            'zh' => ['original_language' => '汉语', 'synopsis' => '魏、蜀、吴三国近百年的群雄逐鹿，充满著名的谋略与英雄。'],
            'ko' => ['original_language' => '중국어', 'synopsis' => '위·촉·오 세 나라가 백 년 가까이 패권을 다툰 이야기로, 이름난 계략과 영웅들이 가득하다.'],
            'ja' => ['original_language' => '中国語', 'synopsis' => '魏・蜀・呉の三国が百年近くにわたり覇を競う物語。名高い策略と英雄たちが登場する。'],
        ],
        'tay-du-ky' => [
            'zh' => ['original_language' => '汉语', 'synopsis' => '唐僧与孙悟空、猪八戒、沙僧历经九九八十一难，前往西天取经。'],
            'ko' => ['original_language' => '중국어', 'synopsis' => '삼장법사가 손오공, 저팔계, 사오정과 함께 여든한 가지 고난을 넘어 서천으로 경전을 구하러 간다.'],
            'ja' => ['original_language' => '中国語', 'synopsis' => '三蔵法師が孫悟空、猪八戒、沙悟浄とともに八十一の災難を乗り越え、天竺へ経典を求めて旅をする。'],
        ],
        'thuy-hu' => [
            'zh' => ['original_language' => '汉语', 'synopsis' => '一百零八位好汉聚义梁山泊，对抗北宋末年的贪官污吏。'],
            'ko' => ['original_language' => '중국어', 'synopsis' => '백여덟 명의 호걸이 양산박에 모여 북송 말기의 탐관오리에 맞선다.'],
            'ja' => ['original_language' => '中国語', 'synopsis' => '百八人の好漢が梁山泊に集い、北宋末期の腐敗した役人たちに立ち向かう。'],
        ],
    ];

    public function run(): void
    {
        DB::transaction(function (): void {
            foreach (self::GENRES as $slug => $translations) {
                Genre::query()->where('slug', $slug)->sole()->update(['translations' => $translations]);
            }

            foreach (self::BOOKS as $slug => $translations) {
                Book::query()->where('slug', $slug)->sole()->update(['translations' => $translations]);
            }
        });
    }
}
