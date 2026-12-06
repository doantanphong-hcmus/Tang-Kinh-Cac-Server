<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Models\BookOwnership;
use App\Models\PaymentOrder;
use App\Models\PaymentRefund;
use App\Models\PaymentTransaction;
use App\Models\User;
use App\Models\VipPeriod;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

final class PaymentSupportCommandTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
    }

    public function test_review_lists_only_open_problems(): void
    {
        PaymentTransaction::factory()->create(['match_status' => 'amount_mismatch', 'content' => 'OPEN PROBLEM']);
        PaymentTransaction::factory()->create(['match_status' => 'resolved', 'content' => 'DONE ALREADY']);
        $open = PaymentOrder::factory()->underReview('late')->create();
        $refunded = PaymentOrder::factory()->underReview()->create(['refund_status' => 'pending']);

        $this->artisan('payments:review')
            ->expectsOutputToContain('OPEN PROBLEM')
            ->doesntExpectOutputToContain('DONE ALREADY')
            ->expectsOutputToContain($open->reference)
            ->doesntExpectOutputToContain($refunded->reference)
            ->assertSuccessful();
    }

    public function test_fulfil_honours_a_late_payment_and_leaves_an_audit_row(): void
    {
        $order = PaymentOrder::factory()->underReview('late')->create();
        $transaction = PaymentTransaction::factory()->create(['matched_order_id' => $order->id, 'match_status' => 'late']);

        $this->artisan('payments:resolve', ['transaction' => $transaction->id, '--fulfil' => true, '--note' => 'Honour quote'])->assertSuccessful();

        $this->assertDatabaseHas('payment_orders', ['id' => $order->id, 'status' => 'paid', 'review_reason' => null]);
        $this->assertDatabaseHas('payment_transactions', ['id' => $transaction->id, 'match_status' => 'resolved']);
        $this->assertDatabaseHas('book_ownerships', ['order_id' => $order->id, 'user_id' => $order->user_id, 'revoked_at' => null]);
        $this->assertDatabaseHas('payment_resolutions', ['transaction_id' => $transaction->id, 'order_id' => $order->id, 'action' => 'fulfil', 'note' => 'Honour quote']);
    }

    public function test_fulfil_links_a_transfer_without_reference_to_the_named_order(): void
    {
        $order = PaymentOrder::factory()->vipPackage()->expired()->create();
        $transaction = PaymentTransaction::factory()->create(['content' => 'chuyen tien', 'match_status' => 'unmatched']);

        $this->artisan('payments:resolve', ['transaction' => $transaction->id, '--order' => strtolower($order->reference), '--fulfil' => true, '--note' => 'Reader sent screenshot'])
            ->assertSuccessful();

        $this->assertDatabaseHas('payment_transactions', ['id' => $transaction->id, 'matched_order_id' => $order->id, 'match_status' => 'resolved']);
        $this->assertSame(now()->addDays(30)->toIso8601String(), User::query()->findOrFail($order->user_id)->vip_expires_at?->toIso8601String());
    }

    public function test_resolve_refuses_unsafe_requests_without_changing_anything(): void
    {
        $paid = PaymentOrder::factory()->paid()->create();
        $secondTransfer = PaymentTransaction::factory()->create(['matched_order_id' => $paid->id, 'match_status' => 'order_closed']);
        $matched = PaymentTransaction::factory()->create(['match_status' => 'matched']);

        $this->artisan('payments:resolve', ['transaction' => $secondTransfer->id, '--fulfil' => true, '--note' => 'x'])->assertFailed();
        $this->artisan('payments:resolve', ['transaction' => $matched->id, '--dismiss' => true, '--note' => 'x'])->assertFailed();
        $this->artisan('payments:resolve', ['transaction' => $secondTransfer->id, '--fulfil' => true, '--dismiss' => true, '--note' => 'x'])->assertFailed();
        $this->artisan('payments:resolve', ['transaction' => $secondTransfer->id, '--dismiss' => true])->assertFailed();

        $this->assertDatabaseHas('payment_transactions', ['id' => $secondTransfer->id, 'match_status' => 'order_closed']);
        $this->assertDatabaseCount('payment_resolutions', 0);
    }

    public function test_dismiss_closes_a_transfer_without_granting_access(): void
    {
        $transaction = PaymentTransaction::factory()->create(['match_status' => 'unmatched']);

        $this->artisan('payments:resolve', ['transaction' => $transaction->id, '--dismiss' => true, '--note' => 'Returned to sender'])->assertSuccessful();

        $this->assertDatabaseHas('payment_transactions', ['id' => $transaction->id, 'match_status' => 'resolved', 'matched_order_id' => null]);
        $this->assertDatabaseHas('payment_resolutions', ['transaction_id' => $transaction->id, 'order_id' => null, 'action' => 'dismiss']);
        $this->assertDatabaseCount('book_ownerships', 0);
    }

    public function test_refund_without_revoke_keeps_access_and_completes_in_two_steps(): void
    {
        [$order, $ownership] = $this->paidBookOrder();

        $this->artisan('payments:refund', ['reference' => $order->reference, '--amount' => 20000, '--note' => 'Goodwill'])->assertSuccessful();
        $refund = PaymentRefund::query()->sole();

        $this->assertSame('pending', $order->fresh()?->refund_status);
        $this->assertNull($ownership->fresh()?->revoked_at);

        $this->artisan('payments:refund-complete', ['refund' => $refund->id, '--bank-ref' => 'FT123'])->assertSuccessful();

        $this->assertDatabaseHas('payment_refunds', ['id' => $refund->id, 'status' => 'completed', 'bank_reference' => 'FT123']);
        $this->assertSame('completed', $order->fresh()?->refund_status);
        $this->artisan('payments:refund-complete', ['refund' => $refund->id, '--bank-ref' => 'FT123'])->assertFailed();
    }

    public function test_refund_cannot_exceed_what_was_received(): void
    {
        [$order] = $this->paidBookOrder();

        $this->artisan('payments:refund', ['reference' => $order->reference, '--amount' => 30000, '--note' => 'part'])->assertSuccessful();
        $this->artisan('payments:refund', ['reference' => $order->reference, '--amount' => 19001, '--note' => 'too much'])->assertFailed();
        $this->artisan('payments:refund', ['reference' => $order->reference, '--amount' => 0, '--note' => 'zero'])->assertFailed();

        $this->assertDatabaseCount('payment_refunds', 1);
    }

    public function test_revoking_a_book_refund_touches_only_that_order(): void
    {
        [$order, $ownership] = $this->paidBookOrder();
        $otherBook = BookOwnership::factory()->create(['user_id' => $order->user_id]);

        $this->artisan('payments:refund', ['reference' => $order->reference, '--amount' => 49000, '--revoke-access' => true, '--note' => 'Bought by mistake'])
            ->assertSuccessful();

        $this->assertDatabaseHas('book_ownerships', ['id' => $ownership->id, 'revoked_by_refund_id' => PaymentRefund::query()->sole()->id]);
        $this->assertNotNull($ownership->fresh()?->revoked_at);
        $this->assertNull($otherBook->fresh()?->revoked_at);
        $this->assertDatabaseCount('book_ownerships', 2);
    }

    public function test_revoking_a_vip_refund_removes_only_its_unused_time(): void
    {
        $user = User::factory()->create();
        $user->vip_expires_at = now()->addDays(50);
        $user->save();
        $current = VipPeriod::factory()->create(['user_id' => $user->id, 'starts_at' => now()->subDays(10), 'ends_at' => now()->addDays(20)]);
        $renewal = VipPeriod::factory()->create(['user_id' => $user->id, 'starts_at' => now()->addDays(20), 'ends_at' => now()->addDays(50)]);
        PaymentTransaction::factory()->create(['matched_order_id' => $renewal->order_id, 'match_status' => 'matched', 'amount_vnd' => 69000]);

        $this->artisan('payments:refund', ['reference' => $renewal->order->reference, '--amount' => 69000, '--revoke-access' => true, '--note' => 'Renewal by mistake'])
            ->assertSuccessful();

        $this->assertSame(now()->addDays(20)->toIso8601String(), $user->fresh()?->vip_expires_at?->toIso8601String());
        $this->assertNotNull($renewal->fresh()?->revoked_at);
        $this->assertNull($current->fresh()?->revoked_at);
    }

    /**
     * @return array{PaymentOrder, BookOwnership}
     */
    private function paidBookOrder(): array
    {
        $order = PaymentOrder::factory()->paid()->create();
        PaymentTransaction::factory()->create(['matched_order_id' => $order->id, 'match_status' => 'matched', 'amount_vnd' => $order->amount_vnd]);

        return [$order, BookOwnership::factory()->create(['user_id' => $order->user_id, 'book_id' => $order->book_id, 'order_id' => $order->id])];
    }
}
