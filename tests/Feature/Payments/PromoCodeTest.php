<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Models\Book;
use App\Models\PaymentOrder;
use App\Models\PromoCode;
use App\Models\User;
use App\Models\WalletEntry;
use Database\Seeders\PromoCodeSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PromoCodeTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Book $book;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->book = Book::factory()->published()->premium(49000)->create();
    }

    public function test_quote_applies_vip_first_then_the_code_on_what_is_left(): void
    {
        $promo = PromoCode::factory()->create(['code' => 'DOCGIAMOI']);
        Sanctum::actingAs($this->readerWithBalance(100000, vip: true));

        $this->quote(' docGiaMoi ')
            ->assertOk()
            ->assertJsonPath('data.list_price_vnd', 49000)
            ->assertJsonPath('data.discount_vnd', 11515)
            ->assertJsonPath('data.discount_reason', 'vip_member')
            ->assertJsonPath('data.amount_vnd', 37485)
            ->assertJsonPath('data.discounts', [
                ['type' => 'vip_member', 'code' => null, 'percent' => 10, 'amount_vnd' => 4900],
                ['type' => 'promo_code', 'code' => 'DOCGIAMOI', 'percent' => 15, 'amount_vnd' => 6615],
            ]);
        $this->quote()->assertOk()
            ->assertJsonPath('data.amount_vnd', 44100)
            ->assertJsonPath('data.discounts', [['type' => 'vip_member', 'code' => null, 'percent' => 10, 'amount_vnd' => 4900]]);

        $this->assertSame(0, $promo->fresh()?->used_count);
    }

    public function test_quote_without_vip_and_each_discount_is_rounded_down(): void
    {
        PromoCode::factory()->create(['code' => 'GIAM15']);
        $oddPrice = Book::factory()->published()->premium(49999)->create();

        Sanctum::actingAs(User::factory()->create());
        $this->quote('GIAM15')
            ->assertJsonPath('data.discount_reason', null)
            ->assertJsonPath('data.amount_vnd', 41650)
            ->assertJsonPath('data.discounts', [['type' => 'promo_code', 'code' => 'GIAM15', 'percent' => 15, 'amount_vnd' => 7350]]);
        $this->quote()->assertJsonPath('data.amount_vnd', 49000)->assertJsonPath('data.discounts', []);

        // VIP: 4,999.9 becomes 4,999, leaving 45,000; the code then takes 6,750.
        Sanctum::actingAs(User::factory()->vip()->create());
        $this->quote('GIAM15', $oddPrice)->assertJsonPath('data.discount_vnd', 11749)->assertJsonPath('data.amount_vnd', 38250);
    }

    public function test_each_unusable_code_is_refused_by_quote_and_purchase_without_charging(): void
    {
        $reader = $this->readerWithBalance(500000);
        PaymentOrder::factory()->paid()->for($reader)->create();
        PromoCode::factory()->create(['code' => 'TAT', 'is_active' => false]);
        PromoCode::factory()->create(['code' => 'CHUATOI', 'starts_at' => now()->addMinute()]);
        PromoCode::factory()->expired()->create(['code' => 'HETHAN']);
        PromoCode::factory()->create(['code' => 'VUAHET', 'ends_at' => now()]);
        PromoCode::factory()->usedUp()->create(['code' => 'HETLUOT']);
        PromoCode::factory()->create(['code' => 'NGUOIMOI', 'new_buyers_only' => true]);
        PromoCode::factory()->create(['code' => 'SACHKHAC'])->books()->attach(Book::factory()->create());
        Sanctum::actingAs($reader);

        foreach ([
            'KHONGCO' => 'PROMO_CODE_INVALID',
            '0' => 'PROMO_CODE_INVALID',
            "MÃ\0LẠ" => 'PROMO_CODE_INVALID',
            'TAT' => 'PROMO_CODE_INVALID',
            'CHUATOI' => 'PROMO_CODE_INVALID',
            'HETHAN' => 'PROMO_CODE_EXPIRED',
            'VUAHET' => 'PROMO_CODE_EXPIRED',
            'HETLUOT' => 'PROMO_CODE_USED_UP',
            'NGUOIMOI' => 'PROMO_CODE_NOT_ELIGIBLE',
            'SACHKHAC' => 'PROMO_CODE_NOT_APPLICABLE',
        ] as $code => $error) {
            Cache::flush(); // Starts a fresh rate limit, which has its own test.
            $this->quote((string) $code)->assertUnprocessable()->assertJsonPath('error.code', $error);
            $this->purchase((string) $code)->assertUnprocessable()->assertJsonPath('error.code', $error);
        }

        $this->assertSame(500000, $reader->fresh()?->balance_vnd);
        $this->assertSame(2, PaymentOrder::query()->count());
        $this->assertDatabaseCount('book_ownerships', 0);
    }

    public function test_a_code_limited_to_books_works_for_them_and_never_for_vip_packages(): void
    {
        PromoCode::factory()->create(['code' => 'MOTSACH'])->books()->attach($this->book);
        Sanctum::actingAs($this->readerWithBalance(500000));
        $package = ['product_type' => 'vip_package', 'package_code' => 'vip_1m'];

        $this->quote('MOTSACH')->assertOk()->assertJsonPath('data.amount_vnd', 41650);
        $this->getJson('/api/v1/payments/quote?'.http_build_query($package + ['promo_code' => 'MOTSACH']))
            ->assertUnprocessable()->assertJsonPath('error.code', 'PROMO_CODE_NOT_APPLICABLE');
        $this->postJson('/api/v1/payments/purchases', $package + ['promo_code' => 'MOTSACH', 'request_id' => fake()->uuid()])
            ->assertUnprocessable()->assertJsonPath('error.code', 'PROMO_CODE_NOT_APPLICABLE');
        $this->getJson('/api/v1/payments/quote?'.http_build_query($package))->assertOk()->assertJsonPath('data.discounts', []);
    }

    public function test_purchase_charges_the_discounted_price_and_the_order_keeps_its_discounts(): void
    {
        $promo = PromoCode::factory()->create(['code' => 'DOCGIAMOI', 'max_uses' => 5]);
        $reader = $this->readerWithBalance(100000, vip: true);
        $discounts = [
            ['type' => 'vip_member', 'code' => null, 'percent' => 10, 'amount_vnd' => 4900],
            ['type' => 'promo_code', 'code' => 'DOCGIAMOI', 'percent' => 15, 'amount_vnd' => 6615],
        ];
        Sanctum::actingAs($reader);

        $reference = $this->purchase('docgiamoi')
            ->assertCreated()
            ->assertJsonPath('data.amount_vnd', 37485)
            ->assertJsonPath('data.discount_vnd', 11515)
            ->assertJsonPath('data.discounts', $discounts)
            ->json('data.reference');
        $this->assertSame(1, $promo->fresh()?->used_count);
        $this->assertSame(62515, $reader->fresh()?->balance_vnd);

        $promo->update(['percent' => 50, 'is_active' => false]);

        $this->getJson("/api/v1/payments/orders/{$reference}")
            ->assertJsonPath('data.amount_vnd', 37485)->assertJsonPath('data.discounts', $discounts);
        $this->getJson('/api/v1/payments/orders')
            ->assertJsonPath('data.0.discounts', $discounts)->assertJsonPath('data.1.discounts', []);
    }

    public function test_a_retry_returns_the_first_order_even_after_the_code_ended_but_another_code_is_refused(): void
    {
        $promo = PromoCode::factory()->create(['code' => 'MOTLAN', 'max_uses' => 1]);
        PromoCode::factory()->create(['code' => 'MAKHAC']);
        $reader = $this->readerWithBalance(100000);
        $requestId = fake()->uuid();
        Sanctum::actingAs($reader);

        $reference = $this->purchase('MOTLAN', $requestId)->assertCreated()->json('data.reference');
        $this->purchase('motlan', $requestId)->assertOk()->assertJsonPath('data.reference', $reference);
        $promo->update(['ends_at' => now()]);
        $this->purchase('MOTLAN', $requestId)->assertOk()->assertJsonPath('data.reference', $reference);

        foreach (['MAKHAC', null] as $otherCode) {
            $this->purchase($otherCode, $requestId)->assertConflict()->assertJsonPath('error.code', 'PURCHASE_REQUEST_REUSED');
        }

        $this->assertSame(1, $promo->fresh()?->used_count);
        $this->assertSame(58350, $reader->fresh()?->balance_vnd);
    }

    public function test_adding_a_code_to_an_earlier_request_without_one_is_refused(): void
    {
        PromoCode::factory()->create(['code' => 'THEMSAU']);
        $requestId = fake()->uuid();
        Sanctum::actingAs($this->readerWithBalance(100000));

        $this->purchase(null, $requestId)->assertCreated()->assertJsonPath('data.discounts', []);
        $this->purchase('THEMSAU', $requestId)->assertConflict()->assertJsonPath('error.code', 'PURCHASE_REQUEST_REUSED');
    }

    public function test_the_last_use_goes_to_one_reader(): void
    {
        $promo = PromoCode::factory()->create(['code' => 'LUOTCUOI', 'max_uses' => 2, 'used_count' => 1]);

        Sanctum::actingAs($this->readerWithBalance(100000));
        $this->purchase('LUOTCUOI')->assertCreated();

        $loser = $this->readerWithBalance(100000);
        Sanctum::actingAs($loser);
        $this->purchase('LUOTCUOI')->assertUnprocessable()->assertJsonPath('error.code', 'PROMO_CODE_USED_UP');

        $this->assertSame(2, $promo->fresh()?->used_count);
        $this->assertSame(100000, $loser->fresh()?->balance_vnd);
    }

    public function test_a_purchase_that_fails_uses_nothing(): void
    {
        $promo = PromoCode::factory()->create(['code' => 'THIEUTIEN', 'max_uses' => 1]);
        $reader = $this->readerWithBalance(41649);
        Sanctum::actingAs($reader);

        $this->purchase('THIEUTIEN')->assertStatus(402)->assertJsonPath('error.code', 'INSUFFICIENT_BALANCE');

        $this->assertSame(0, $promo->fresh()?->used_count);
        $this->assertSame(41649, $reader->fresh()?->balance_vnd);
    }

    public function test_a_refund_returns_only_what_was_paid_and_gives_no_use_or_new_buyer_status_back(): void
    {
        $promo = PromoCode::factory()->create(['code' => 'DOCGIAMOI', 'new_buyers_only' => true]);
        PromoCode::factory()->create(['code' => 'NGUOIMOI2', 'new_buyers_only' => true]);
        $reader = $this->readerWithBalance(100000);
        Sanctum::actingAs($reader);
        $reference = $this->purchase('DOCGIAMOI')->assertCreated()->json('data.reference');

        $this->artisan('payments:refund', ['reference' => $reference, '--amount' => 41651, '--note' => 'Quá số đã trả'])->assertFailed();
        $this->artisan('payments:refund', ['reference' => $reference, '--amount' => 41650, '--note' => 'Hoàn', '--revoke-access' => true])->assertSuccessful();

        $this->assertSame(100000, $reader->fresh()?->balance_vnd);
        $this->assertSame(1, $promo->fresh()?->used_count);
        // Both rules are broken here; having used this very code is the more useful thing to tell the reader.
        $this->purchase('DOCGIAMOI')->assertUnprocessable()->assertJsonPath('error.code', 'PROMO_CODE_ALREADY_USED');
        $this->purchase('NGUOIMOI2')->assertUnprocessable()->assertJsonPath('error.code', 'PROMO_CODE_NOT_ELIGIBLE');
    }

    public function test_only_quotes_with_a_code_are_limited_per_reader(): void
    {
        PromoCode::factory()->create(['code' => 'GIAM15']);
        Sanctum::actingAs(User::factory()->create());

        foreach (range(1, 10) as $attempt) {
            $this->quote('SAI'.$attempt)->assertUnprocessable();
        }
        $this->quote('GIAM15')->assertTooManyRequests()->assertJsonPath('error.code', 'TOO_MANY_REQUESTS');
        $this->quote()->assertOk();

        Sanctum::actingAs(User::factory()->create());
        $this->quote('GIAM15')->assertOk();
    }

    public function test_staff_create_disable_and_enable_a_code(): void
    {
        $this->artisan('promo:create', [
            'code' => 'tet2027', '--percent' => '20', '--starts' => '2027-02-01 00:00', '--ends' => '2027-02-15 23:59',
            '--books' => (string) $this->book->id, '--new-buyers' => true, '--max-uses' => '100',
        ])->assertSuccessful();

        $promo = PromoCode::query()->where('code', 'TET2027')->sole();
        $this->assertSame('2027-01-31T17:00:00+00:00', $promo->starts_at->toIso8601String());
        $this->assertSame('2027-02-15T16:59:00+00:00', $promo->ends_at->toIso8601String());
        $this->assertSame([20, true, 100, true], [$promo->percent, $promo->new_buyers_only, $promo->max_uses, $promo->is_active]);
        $this->assertSame([$this->book->id], $promo->books()->pluck('books.id')->all());

        $this->artisan('promo:disable', ['code' => 'tet2027'])->assertSuccessful();
        $this->assertFalse($promo->fresh()?->is_active);
        $this->artisan('promo:disable', ['code' => 'TET2027', '--undo' => true])->assertSuccessful();
        $this->assertTrue($promo->fresh()?->is_active);
        $this->artisan('promo:disable', ['code' => 'KHONGCO'])->assertFailed();
    }

    public function test_create_refuses_invalid_terms(): void
    {
        PromoCode::factory()->create(['code' => 'DACO']);
        $valid = ['code' => 'MOI', '--percent' => '20', '--starts' => '2027-02-01 00:00', '--ends' => '2027-02-15 23:59'];

        foreach ([
            ['code' => 'daco'],
            ['code' => ''],
            ['code' => 'CÓ DẤU'],
            ['--percent' => '100'],
            ['--percent' => '12.5'],
            ['--ends' => '2027-01-01 00:00'],
            ['--starts' => '01/02/2027'],
            ['--books' => ''],
            ['--books' => '999999'],
            ['--max-uses' => '0'],
        ] as $change) {
            $this->artisan('promo:create', array_merge($valid, $change))->assertFailed();
        }

        $this->assertSame(1, PromoCode::query()->count());
    }

    public function test_seeder_adds_one_working_one_expired_and_one_used_up_code(): void
    {
        $this->seed(PromoCodeSeeder::class);
        $this->seed(PromoCodeSeeder::class);
        Sanctum::actingAs(User::factory()->create());

        $this->assertSame(3, PromoCode::query()->count());
        $this->quote('DOCGIAMOI')->assertOk()->assertJsonPath('data.amount_vnd', 41650);
        $this->quote('HETHAN')->assertJsonPath('error.code', 'PROMO_CODE_EXPIRED');
        $this->quote('HETLUOT')->assertJsonPath('error.code', 'PROMO_CODE_USED_UP');
    }

    private function quote(?string $promoCode = null, ?Book $book = null): TestResponse
    {
        return $this->getJson('/api/v1/payments/quote?'.http_build_query([
            'product_type' => 'book',
            'book_id' => ($book ?? $this->book)->id,
            'promo_code' => $promoCode,
        ]));
    }

    private function purchase(?string $promoCode, ?string $requestId = null): TestResponse
    {
        return $this->postJson('/api/v1/payments/purchases', [
            'product_type' => 'book',
            'book_id' => $this->book->id,
            'promo_code' => $promoCode,
            'request_id' => $requestId ?? fake()->uuid(),
        ]);
    }

    private function readerWithBalance(int $amountVnd, bool $vip = false): User
    {
        $reader = ($vip ? User::factory()->vip() : User::factory())->create();
        WalletEntry::post($reader, 'top_up', $amountVnd, PaymentOrder::factory()->topUp($amountVnd)->paid()->for($reader)->create());

        return $reader;
    }
}
