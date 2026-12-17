<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Models\Book;
use App\Models\BookOwnership;
use App\Models\PaymentOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The plan §6.4 rule table, end to end through the SePay webhook: one test per row plus the replay and race cases.
 */
final class PaymentWebhookTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string KEY = 'test-sepay-key';

    private const string ACCOUNT = '96247TKC0001';

    private int $nextTransactionId = 1;

    protected function setUp(): void
    {
        parent::setUp();

        config(['payments.sepay.webhook_api_key' => self::KEY, 'payments.bank.account_number' => self::ACCOUNT]);
        $this->freezeSecond();
    }

    public function test_exact_transfer_in_the_window_pays_a_book_order_and_grants_ownership(): void
    {
        $order = PaymentOrder::factory()->create(['book_id' => Book::factory()->premium()]);

        // Bank apps often lower-case or decorate the description.
        $this->transfer($order, ['content' => 'MBVCB.123 '.strtolower($order->reference).' chuyen tien'])->assertOk();

        $this->assertOrder($order, 'paid', null);
        $this->assertTransaction('1', $order, 'matched');
        $this->assertTrue($order->user->ownsBook($order->book));
        $this->assertDatabaseHas('book_ownerships', ['order_id' => $order->id, 'revoked_at' => null]);
    }

    public function test_a_transfer_made_in_the_window_but_notified_after_expiry_still_pays(): void
    {
        $order = PaymentOrder::factory()->expired()->create(['expires_at' => now()->subMinutes(10)]);

        $this->transfer($order, ['transactionDate' => $this->bankTime(now()->subMinutes(11))])->assertOk();

        $this->assertOrder($order, 'paid', null);
        $this->assertTransaction('1', $order, 'matched');
    }

    /**
     * @param  array<string, mixed>  $orderState
     * @param  array<string, mixed>  $transferOverrides
     */
    #[DataProvider('reviewCases')]
    public function test_a_transfer_that_breaks_a_rule_sends_the_order_to_review_without_granting(
        array $orderState,
        array $transferOverrides,
        string $reason,
    ): void {
        $order = PaymentOrder::factory()->create($orderState);

        $this->transfer($order, $transferOverrides)->assertOk();

        $this->assertOrder($order, 'under_review', $reason);
        $this->assertTransaction('1', $order, $reason);
        $this->assertDatabaseCount('book_ownerships', 0);
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, mixed>, string}>
     */
    public static function reviewCases(): array
    {
        return [
            'wrong amount' => [[], ['transferAmount' => 48000], 'amount_mismatch'],
            // The default transfer is dated now, after this window closed.
            'bank time after the window' => [['status' => 'expired', 'expires_at' => Carbon::parse('-5 minutes')], [], 'late'],
            'reader cancelled then paid' => [['status' => 'cancelled', 'cancelled_at' => Carbon::parse('-1 minute')], [], 'order_closed'],
        ];
    }

    public function test_a_book_already_owned_through_another_order_goes_to_review(): void
    {
        $user = User::factory()->create();
        $book = Book::factory()->premium()->create();
        $first = PaymentOrder::factory()->for($user)->for($book)->create();
        $second = PaymentOrder::factory()->for($user)->for($book)->create();

        $this->transfer($first)->assertOk();
        $this->transfer($second)->assertOk();

        $this->assertOrder($first, 'paid', null);
        $this->assertOrder($second, 'under_review', 'already_owned');
        $this->assertTransaction('2', $second, 'already_owned');
        $this->assertSame(1, BookOwnership::query()->where('user_id', $user->id)->count());
    }

    public function test_replays_and_a_second_transfer_for_a_paid_order_grant_nothing_more(): void
    {
        $order = PaymentOrder::factory()->create();

        $this->transfer($order, ['id' => 77])->assertOk();
        $this->transfer($order, ['id' => 77])->assertOk();
        $this->transfer($order, ['id' => 78])->assertOk();

        $this->assertOrder($order, 'paid', null);
        $this->assertTransaction('77', $order, 'matched');
        // Kept for support to refund via payments:review.
        $this->assertTransaction('78', $order, 'order_closed');
        $this->assertDatabaseCount('payment_transactions', 2);
        $this->assertDatabaseCount('book_ownerships', 1);
    }

    public function test_a_top_up_credits_the_balance_once_however_often_the_bank_reports_it(): void
    {
        $user = User::factory()->create();
        $order = PaymentOrder::factory()->topUp(500000)->for($user)->create();
        $mismatch = PaymentOrder::factory()->topUp(100000)->for($user)->create();

        $this->transfer($order, ['id' => 91])->assertOk();
        $this->transfer($order, ['id' => 91])->assertOk();
        $this->transfer($order, ['id' => 92])->assertOk();
        $this->transfer($mismatch, ['transferAmount' => 99000])->assertOk();

        $this->assertOrder($order, 'paid', null);
        $this->assertTransaction('92', $order, 'order_closed');
        $this->assertOrder($mismatch, 'under_review', 'amount_mismatch');
        $this->assertSame(500000, $user->fresh()?->balance_vnd);
        $this->assertDatabaseHas('wallet_entries', ['order_id' => $order->id, 'type' => 'top_up', 'amount_vnd' => 500000, 'balance_after_vnd' => 500000]);
        $this->assertDatabaseCount('wallet_entries', 1);
    }

    public function test_transfers_that_cannot_be_tied_to_one_order_are_kept_for_support(): void
    {
        $order = PaymentOrder::factory()->create();
        $other = PaymentOrder::factory()->create();

        $this->transfer($order, ['content' => 'chuyen tien mua sach'])->assertOk();
        $this->transfer($order, ['content' => 'TKCZZZZZZZZ'])->assertOk();
        $this->transfer($order, ['content' => "{$order->reference} {$other->reference}"])->assertOk();
        $this->transfer($order, ['transferType' => 'out'])->assertOk();
        $this->transfer($order, ['accountNumber' => '0000', 'subAccount' => null])->assertOk();

        $this->assertDatabaseHas('payment_transactions', ['provider_transaction_id' => '1', 'match_status' => 'unmatched', 'matched_order_id' => null]);
        $this->assertDatabaseHas('payment_transactions', ['provider_transaction_id' => '2', 'match_status' => 'unmatched']);
        $this->assertDatabaseHas('payment_transactions', ['provider_transaction_id' => '3', 'match_status' => 'ambiguous_reference']);
        $this->assertDatabaseHas('payment_transactions', ['provider_transaction_id' => '4', 'match_status' => null]);
        $this->assertDatabaseHas('payment_transactions', ['provider_transaction_id' => '5', 'match_status' => 'recipient_mismatch']);
        $this->assertOrder($order, 'pending', null);
        $this->assertOrder($other, 'pending', null);
    }

    public function test_vip_starts_at_confirmation_and_renewals_keep_remaining_days(): void
    {
        $lapsed = User::factory()->create(['vip_expires_at' => now()->subDays(5)]);
        $active = User::factory()->create(['vip_expires_at' => now()->addDays(10)]);
        $lapsedOrder = PaymentOrder::factory()->vipPackage()->for($lapsed)->create();
        $activeOrder = PaymentOrder::factory()->vipPackage()->for($active)->create();

        $this->transfer($lapsedOrder)->assertOk();
        $this->transfer($activeOrder)->assertOk();

        $this->assertDatabaseHas('vip_periods', ['order_id' => $lapsedOrder->id, 'starts_at' => now(), 'ends_at' => now()->addDays(30)]);
        $this->assertDatabaseHas('vip_periods', ['order_id' => $activeOrder->id, 'starts_at' => now()->addDays(10), 'ends_at' => now()->addDays(40)]);
        $this->assertTrue($lapsed->fresh()?->vip_expires_at?->equalTo(now()->addDays(30)));
        $this->assertTrue($active->fresh()?->vip_expires_at?->equalTo(now()->addDays(40)));
        $this->assertOrder($lapsedOrder, 'paid', null);
    }

    public function test_two_vip_packages_confirmed_back_to_back_stack(): void
    {
        $user = User::factory()->create(['vip_expires_at' => null]);
        $month = PaymentOrder::factory()->vipPackage()->for($user)->create();
        $quarter = PaymentOrder::factory()->vipPackage()->for($user)->create([
            'vip_package_code' => 'vip_3m', 'list_price_vnd' => 179000, 'amount_vnd' => 179000, 'vip_duration_days' => 90,
        ]);

        $this->transfer($month)->assertOk();
        $this->transfer($quarter)->assertOk();
        $this->transfer($quarter)->assertOk();

        $this->assertDatabaseCount('vip_periods', 2);
        $this->assertDatabaseHas('vip_periods', ['order_id' => $quarter->id, 'starts_at' => now()->addDays(30), 'ends_at' => now()->addDays(120)]);
        $this->assertTrue($user->fresh()?->vip_expires_at?->equalTo(now()->addDays(120)));
    }

    public function test_expire_command_closes_only_unpaid_orders_past_their_window(): void
    {
        $stale = PaymentOrder::factory()->create(['expires_at' => now()->subMinute()]);
        $live = PaymentOrder::factory()->create();
        $paid = PaymentOrder::factory()->paid()->create(['expires_at' => now()->subMinute()]);

        $this->artisan('payments:expire-orders')->expectsOutput('Expired 1 unpaid orders.')->assertSuccessful();

        $this->assertOrder($stale, 'expired', null);
        $this->assertOrder($live, 'pending', null);
        $this->assertOrder($paid, 'paid', null);
    }

    private function assertOrder(PaymentOrder $order, string $status, ?string $reason): void
    {
        $order->refresh();
        $this->assertSame([$status, $reason], [$order->status, $order->review_reason]);
        $this->assertSame($status === 'paid', $order->paid_at !== null);
    }

    private function assertTransaction(string $providerTransactionId, PaymentOrder $order, string $matchStatus): void
    {
        $this->assertDatabaseHas('payment_transactions', [
            'provider_transaction_id' => $providerTransactionId,
            'matched_order_id' => $order->id,
            'match_status' => $matchStatus,
        ]);
    }

    private function bankTime(Carbon $time): string
    {
        return $time->copy()->setTimezone('Asia/Ho_Chi_Minh')->format('Y-m-d H:i:s');
    }

    /**
     * Sends an exact, in-window SePay notice for the order unless overridden; each call gets a new SePay id.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function transfer(PaymentOrder $order, array $overrides = []): TestResponse
    {
        $payload = array_merge([
            'id' => $this->nextTransactionId++,
            'gateway' => 'BIDV',
            'transactionDate' => $this->bankTime(now()),
            'accountNumber' => '8810123456789',
            'subAccount' => self::ACCOUNT,
            'code' => null,
            'content' => "{$order->reference} chuyen tien",
            'transferType' => 'in',
            'transferAmount' => $order->amount_vnd,
            'referenceCode' => 'FT26344123456',
        ], $overrides);

        return $this->postJson('/api/v1/payments/sepay/webhook', $payload, ['Authorization' => 'Apikey '.self::KEY]);
    }
}
