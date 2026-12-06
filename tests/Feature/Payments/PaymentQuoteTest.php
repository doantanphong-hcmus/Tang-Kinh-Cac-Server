<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Models\Book;
use App\Models\BookOwnership;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PaymentQuoteTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_standard_reader_pays_the_list_price_for_a_book(): void
    {
        $book = Book::factory()->published()->premium(49000)->create();
        Sanctum::actingAs(User::factory()->create());

        $this->getJson("/api/v1/payments/quote?product_type=book&book_id={$book->id}")
            ->assertOk()
            ->assertJsonPath('data.product.type', 'book')
            ->assertJsonPath('data.product.book.id', $book->id)
            ->assertJsonPath('data.product.book.access_level', 'premium')
            ->assertJsonPath('data.product.vip_package', null)
            ->assertJsonPath('data.list_price_vnd', 49000)
            ->assertJsonPath('data.discount_vnd', 0)
            ->assertJsonPath('data.discount_reason', null)
            ->assertJsonPath('data.amount_vnd', 49000);
    }

    public function test_active_vip_gets_ten_percent_off_a_book_but_expired_vip_does_not(): void
    {
        $book = Book::factory()->published()->vip()->create(['price_vnd' => 49000]);
        $vip = User::factory()->vip()->create();
        Sanctum::actingAs($vip);

        $this->getJson("/api/v1/payments/quote?product_type=book&book_id={$book->id}")
            ->assertOk()
            ->assertJsonPath('data.discount_vnd', 4900)
            ->assertJsonPath('data.discount_reason', 'vip_member')
            ->assertJsonPath('data.amount_vnd', 44100);

        $vip->vip_expires_at = now()->subMinute();
        $vip->save();

        $this->getJson("/api/v1/payments/quote?product_type=book&book_id={$book->id}")
            ->assertJsonPath('data.amount_vnd', 49000);
    }

    public function test_book_quote_rejects_books_that_cannot_be_bought(): void
    {
        $reader = User::factory()->create();
        $owned = Book::factory()->published()->premium()->create();
        BookOwnership::factory()->create(['user_id' => $reader->id, 'book_id' => $owned->id]);
        $cases = [
            Book::factory()->published()->create()->id => [422, 'BOOK_NOT_PURCHASABLE'],
            Book::factory()->published()->vip()->create(['price_vnd' => null])->id => [422, 'BOOK_NOT_PURCHASABLE'],
            Book::factory()->premium()->create()->id => [404, 'BOOK_NOT_FOUND'],
            $owned->id => [409, 'BOOK_ALREADY_OWNED'],
        ];
        Sanctum::actingAs($reader);

        foreach ($cases as $bookId => [$status, $code]) {
            $this->getJson("/api/v1/payments/quote?product_type=book&book_id={$bookId}")
                ->assertStatus($status)
                ->assertJsonPath('error.code', $code);
        }
    }

    public function test_vip_package_quote_starts_now_or_stacks_on_the_current_expiry(): void
    {
        $this->freezeSecond();
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/payments/quote?product_type=vip_package&package_code=vip_3m')
            ->assertOk()
            ->assertJsonPath('data.product.book', null)
            ->assertJsonPath('data.product.vip_package', ['code' => 'vip_3m', 'name' => 'VIP 3 tháng'])
            ->assertJsonPath('data.amount_vnd', 179000)
            ->assertJsonPath('data.discount_vnd', 0)
            ->assertJsonPath('data.vip_duration_days', 90)
            ->assertJsonPath('data.vip_starts_at', now()->utc()->format('Y-m-d\TH:i:s\Z'))
            ->assertJsonPath('data.vip_expires_at', now()->addDays(90)->utc()->format('Y-m-d\TH:i:s\Z'));

        $currentExpiry = now()->addDays(10);
        Sanctum::actingAs(User::factory()->create(['vip_expires_at' => $currentExpiry]));

        $this->getJson('/api/v1/payments/quote?product_type=vip_package&package_code=vip_1m')
            ->assertOk()
            ->assertJsonPath('data.vip_starts_at', $currentExpiry->utc()->format('Y-m-d\TH:i:s\Z'))
            ->assertJsonPath('data.vip_expires_at', now()->addDays(40)->utc()->format('Y-m-d\TH:i:s\Z'));
    }

    public function test_quote_rejects_unknown_packages_and_invalid_queries(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/payments/quote?product_type=vip_package&package_code=vip_forever')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'VIP_PACKAGE_NOT_FOUND');
        $this->getJson('/api/v1/payments/quote')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['product_type'], 'error.fields');
        $this->getJson('/api/v1/payments/quote?product_type=book')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['book_id'], 'error.fields');
        $this->getJson('/api/v1/payments/quote?product_type=vip_package')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['package_code'], 'error.fields');
    }

    public function test_vip_package_list_shows_every_configured_package_with_projected_dates(): void
    {
        $this->freezeSecond();
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/payments/vip-packages')
            ->assertOk()
            ->assertJsonCount(count(config('payments.vip_packages')), 'data')
            ->assertJsonPath('data.0', [
                'code' => 'vip_1m',
                'name' => 'VIP 1 tháng',
                'price_vnd' => 69000,
                'duration_days' => 30,
                'projected_starts_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
                'projected_expires_at' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
                'renewal_note' => 'Thời gian mới được cộng nối tiếp sau hạn VIP hiện tại.',
            ]);
    }

    public function test_quote_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/payments/vip-packages')->assertUnauthorized();
        $this->getJson('/api/v1/payments/quote?product_type=vip_package&package_code=vip_1m')->assertUnauthorized();
    }
}
