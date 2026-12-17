<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Models\Book;
use App\Models\BookOwnership;
use App\Models\PaymentOrder;
use App\Models\User;
use App\Models\WalletEntry;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class WalletPurchaseTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
    }

    public function test_book_purchase_debits_the_vip_discounted_price_and_grants_ownership(): void
    {
        $reader = $this->readerWithBalance(100000, vip: true);
        $book = Book::factory()->published()->premium(49000)->create();
        Sanctum::actingAs($reader);

        $reference = $this->purchase(['product_type' => 'book', 'book_id' => $book->id])
            ->assertCreated()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.amount_vnd', 44100)
            ->assertJsonPath('data.discount_vnd', 4900)
            ->assertJsonPath('data.instructions', null)
            ->assertJsonPath('data.fulfilment.type', 'book_ownership')
            ->assertJsonPath('data.fulfilment.book_id', $book->id)
            ->json('data.reference');

        $this->assertSame(55900, $reader->fresh()?->balance_vnd);
        $this->assertDatabaseHas('book_ownerships', ['user_id' => $reader->id, 'book_id' => $book->id, 'revoked_at' => null]);
        $this->assertDatabaseHas('wallet_entries', ['user_id' => $reader->id, 'type' => 'purchase', 'amount_vnd' => -44100, 'balance_after_vnd' => 55900]);
        $this->assertSame(PaymentOrder::query()->where('reference', $reference)->value('id'), WalletEntry::query()->where('type', 'purchase')->value('order_id'));
        $this->assertWalletConsistent($reader);
    }

    public function test_too_little_balance_changes_nothing(): void
    {
        $reader = $this->readerWithBalance(49000 - 1);
        $book = Book::factory()->published()->premium(49000)->create();
        Sanctum::actingAs($reader);

        $this->purchase(['product_type' => 'book', 'book_id' => $book->id])
            ->assertStatus(402)
            ->assertJsonPath('error.code', 'INSUFFICIENT_BALANCE');

        $this->assertSame(48999, $reader->fresh()?->balance_vnd);
        $this->assertSame(1, PaymentOrder::query()->count());
        $this->assertDatabaseCount('book_ownerships', 0);
        $this->assertWalletConsistent($reader);
    }

    public function test_rejected_products_create_no_order_and_debit_nothing(): void
    {
        $reader = $this->readerWithBalance(1000000);
        $owned = Book::factory()->published()->premium()->create();
        BookOwnership::factory()->for($reader)->for($owned)->create();
        $cases = [
            [['product_type' => 'book', 'book_id' => $owned->id], 409, 'BOOK_ALREADY_OWNED'],
            [['product_type' => 'book', 'book_id' => Book::factory()->published()->create()->id], 422, 'BOOK_NOT_PURCHASABLE'],
            [['product_type' => 'book', 'book_id' => Book::factory()->premium()->create()->id], 404, 'BOOK_NOT_FOUND'],
            [['product_type' => 'vip_package', 'package_code' => 'vip_forever'], 404, 'VIP_PACKAGE_NOT_FOUND'],
            [['product_type' => 'book'], 422, 'VALIDATION_ERROR'],
            [['product_type' => 'vip_package', 'package_code' => 'vip_1m', 'request_id' => 'not-a-uuid'], 422, 'VALIDATION_ERROR'],
        ];
        Sanctum::actingAs($reader);

        foreach ($cases as [$body, $status, $code]) {
            $this->purchase($body)->assertStatus($status)->assertJsonPath('error.code', $code);
        }

        $this->assertSame(1, PaymentOrder::query()->count());
        $this->assertSame(1000000, $reader->fresh()?->balance_vnd);
        $this->assertWalletConsistent($reader);
    }

    public function test_vip_purchase_stacks_on_the_current_membership_and_debits_once(): void
    {
        $reader = $this->readerWithBalance(200000, vip: true);
        Sanctum::actingAs($reader);

        $this->purchase(['product_type' => 'vip_package', 'package_code' => 'vip_1m'])
            ->assertCreated()
            ->assertJsonPath('data.fulfilment.type', 'vip_period')
            ->assertJsonPath('data.fulfilment.ends_at', now()->addDays(60)->utc()->format('Y-m-d\TH:i:s\Z'));

        $this->assertSame(now()->addDays(60)->toIso8601String(), $reader->fresh()?->vip_expires_at?->toIso8601String());
        $this->assertSame(131000, $reader->fresh()?->balance_vnd);
        $this->assertWalletConsistent($reader);
    }

    public function test_a_retried_request_returns_the_first_purchase_and_a_reused_id_is_refused(): void
    {
        $reader = $this->readerWithBalance(200000);
        $book = Book::factory()->published()->premium(49000)->create();
        Sanctum::actingAs($reader);
        $requestId = fake()->uuid();

        $reference = $this->purchase(['product_type' => 'book', 'book_id' => $book->id, 'request_id' => $requestId])
            ->assertCreated()->json('data.reference');
        $this->purchase(['product_type' => 'book', 'book_id' => $book->id, 'request_id' => strtoupper($requestId)])
            ->assertOk()
            ->assertJsonPath('data.reference', $reference);
        $this->purchase(['product_type' => 'vip_package', 'package_code' => 'vip_1m', 'request_id' => $requestId])
            ->assertConflict()
            ->assertJsonPath('error.code', 'PURCHASE_REQUEST_REUSED');

        $this->assertSame(151000, $reader->fresh()?->balance_vnd);
        $this->assertSame(1, WalletEntry::query()->where('type', 'purchase')->count());
        $this->assertWalletConsistent($reader);
    }

    public function test_wallet_shows_only_the_callers_balance_and_ledger(): void
    {
        config(['payments.checkout_enabled' => true]);
        $reader = $this->readerWithBalance(100000);
        $stranger = $this->readerWithBalance(500000);
        Sanctum::actingAs($reader);

        $this->getJson('/api/v1/me/wallet')
            ->assertOk()
            ->assertJsonPath('data.balance_vnd', 100000)
            ->assertJsonPath('data.top_up_amounts_vnd', [50000, 100000, 200000, 500000, 1000000])
            ->assertJsonPath('data.top_up_enabled', true);

        $this->purchase(['product_type' => 'book', 'book_id' => Book::factory()->published()->premium(49000)->create()->id])->assertCreated();

        $this->getJson('/api/v1/me/wallet/entries')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.type', 'purchase')
            ->assertJsonPath('data.0.amount_vnd', -49000)
            ->assertJsonPath('data.0.balance_after_vnd', 51000)
            ->assertJsonPath('data.1.type', 'top_up')
            ->assertJsonPath('data.1.order.product_type', 'top_up')
            ->assertJsonPath('meta.total', 2);
        $this->assertSame(1, WalletEntry::query()->whereBelongsTo($stranger)->count());
    }

    /**
     * A reader whose balance came from one paid top-up, written the way the webhook writes it.
     */
    private function readerWithBalance(int $amountVnd, bool $vip = false): User
    {
        $reader = ($vip ? User::factory()->vip() : User::factory())->create();
        $order = PaymentOrder::factory()->topUp($amountVnd)->paid()->for($reader)->create();
        WalletEntry::post($reader, 'top_up', $amountVnd, $order);

        return $reader;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function purchase(array $body): TestResponse
    {
        return $this->postJson('/api/v1/payments/purchases', $body + ['request_id' => fake()->uuid()]);
    }

    /**
     * The balance column, the ledger sum and the last ledger row must always agree.
     */
    private function assertWalletConsistent(User $reader): void
    {
        $balance = $reader->fresh()?->balance_vnd;
        $entries = WalletEntry::query()->whereBelongsTo($reader);

        $this->assertSame($balance, (int) (clone $entries)->sum('amount_vnd'));
        $this->assertSame($balance, (clone $entries)->latest('id')->value('balance_after_vnd'));
    }
}
