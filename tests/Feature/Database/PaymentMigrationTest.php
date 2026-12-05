<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\Book;
use App\Models\BookOwnership;
use App\Models\PaymentOrder;
use App\Models\PaymentTransaction;
use App\Models\User;
use App\Models\VipPeriod;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PaymentMigrationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_factory_states_produce_valid_orders(): void
    {
        PaymentOrder::factory()->create();
        PaymentOrder::factory()->vipPackage()->paid()->create();
        PaymentOrder::factory()->underReview('late')->create();
        PaymentOrder::factory()->expired()->create();
        VipPeriod::factory()->create();

        $this->assertDatabaseCount('payment_orders', 5);
        $this->assertSame(2, PaymentOrder::query()->where('status', 'paid')->count());
    }

    public function test_duplicate_provider_transaction_is_rejected(): void
    {
        PaymentTransaction::factory()->create(['provider_transaction_id' => '92704']);

        $this->expectException(QueryException::class);

        PaymentTransaction::factory()->create(['provider_transaction_id' => '92704']);
    }

    public function test_second_live_ownership_of_a_book_is_rejected(): void
    {
        $ownership = BookOwnership::factory()->create();

        $this->expectException(QueryException::class);

        BookOwnership::factory()->create(['user_id' => $ownership->user_id, 'book_id' => $ownership->book_id]);
    }

    public function test_book_can_be_owned_again_after_revocation(): void
    {
        $revoked = BookOwnership::factory()->create(['revoked_at' => now()]);

        BookOwnership::factory()->create(['user_id' => $revoked->user_id, 'book_id' => $revoked->book_id]);

        $this->assertDatabaseCount('book_ownerships', 2);
    }

    public function test_second_vip_period_for_the_same_order_is_rejected(): void
    {
        $period = VipPeriod::factory()->create();

        $this->expectException(QueryException::class);

        VipPeriod::factory()->create(['user_id' => $period->user_id, 'order_id' => $period->order_id]);
    }

    public function test_vip_period_must_end_after_it_starts(): void
    {
        $this->expectException(QueryException::class);

        VipPeriod::factory()->create(['starts_at' => now(), 'ends_at' => now()]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    #[DataProvider('invalidOrderProvider')]
    public function test_inconsistent_order_is_rejected(array $attributes): void
    {
        $this->expectException(QueryException::class);

        PaymentOrder::factory()->create($attributes);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidOrderProvider(): array
    {
        return [
            'amount differs from list minus discount' => [['discount_vnd' => 4900, 'amount_vnd' => 49000]],
            'zero amount' => [['list_price_vnd' => 0, 'amount_vnd' => 0]],
            'negative discount' => [['discount_vnd' => -1000, 'amount_vnd' => 50000]],
            'book order without a book' => [['book_id' => null]],
            'book order with a package code' => [['vip_package_code' => 'vip_1m']],
            'unknown status' => [['status' => 'refunded']],
            'paid without paid time' => [['status' => 'paid']],
            'under review without a reason' => [['status' => 'under_review']],
            'cancelled without cancel time' => [['status' => 'cancelled']],
        ];
    }

    public function test_duplicate_order_reference_is_rejected(): void
    {
        PaymentOrder::factory()->create(['reference' => 'TKC7H2K9QXM']);

        $this->expectException(QueryException::class);

        PaymentOrder::factory()->create(['reference' => 'TKC7H2K9QXM']);
    }

    public function test_vip_order_without_duration_is_rejected(): void
    {
        $this->expectException(QueryException::class);

        PaymentOrder::factory()->vipPackage()->create(['vip_duration_days' => null]);
    }

    public function test_user_with_payment_history_cannot_be_deleted(): void
    {
        $order = PaymentOrder::factory()->create();

        $this->expectException(QueryException::class);

        User::query()->whereKey($order->user_id)->delete();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    #[DataProvider('invalidBookPriceProvider')]
    public function test_inconsistent_book_price_is_rejected(array $attributes): void
    {
        $this->expectException(QueryException::class);

        Book::factory()->create($attributes);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidBookPriceProvider(): array
    {
        return [
            'free book with a price' => [['price_vnd' => 49000]],
            'zero price' => [['access_level' => 'premium', 'price_vnd' => 0]],
        ];
    }

    public function test_book_with_payment_history_cannot_be_deleted(): void
    {
        $order = PaymentOrder::factory()->create();

        $this->expectException(QueryException::class);

        Book::query()->whereKey($order->book_id)->delete();
    }
}
