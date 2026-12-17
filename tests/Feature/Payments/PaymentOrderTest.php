<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Actions\Payments\BuildVietQrPayload;
use App\Http\Resources\Api\V1\PaymentOrderResource;
use App\Models\PaymentOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PaymentOrderTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['payments.checkout_enabled' => true, 'payments.bank.account_number' => '0123456789']);
    }

    public function test_only_a_live_pending_order_shows_payment_instructions(): void
    {
        foreach ([PaymentOrder::factory()->paid(), PaymentOrder::factory()->expired(), PaymentOrder::factory()->state(['expires_at' => now()->subMinute()])] as $factory) {
            $order = $factory->create();

            $this->assertNull((new PaymentOrderResource($order))->resolve()['instructions']);
        }

        $this->assertNotNull((new PaymentOrderResource(PaymentOrder::factory()->create()))->resolve()['instructions']);
    }

    public function test_kill_switch_blocks_new_top_ups(): void
    {
        config(['payments.checkout_enabled' => false]);
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/payments/top-ups', ['amount_vnd' => 100000])
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'CHECKOUT_DISABLED');

        $this->assertDatabaseCount('payment_orders', 0);
    }

    public function test_top_up_shows_a_qr_with_the_fixed_amount_and_a_repeat_returns_the_same_order(): void
    {
        $this->freezeSecond();
        $reader = User::factory()->vip()->create();
        Sanctum::actingAs($reader);

        $reference = $this->postJson('/api/v1/payments/top-ups', ['amount_vnd' => 200000])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.product.type', 'top_up')
            ->assertJsonPath('data.product.book', null)
            ->assertJsonPath('data.discount_vnd', 0)
            ->assertJsonPath('data.amount_vnd', 200000)
            ->assertJsonPath('data.expires_at', now()->addMinutes(30)->utc()->format('Y-m-d\TH:i:s\Z'))
            ->assertJsonPath('data.fulfilment', null)
            ->assertJsonPath('data.instructions.account_number', '0123456789')
            ->assertJsonPath('data.instructions.amount_vnd', 200000)
            ->json('data.reference');

        $this->assertMatchesRegularExpression('/^TKC[0-9A-HJKMNP-TV-Z]{8}$/', $reference);
        $this->postJson('/api/v1/payments/top-ups', ['amount_vnd' => 200000])
            ->assertOk()
            ->assertJsonPath('data.reference', $reference)
            ->assertJsonPath('data.instructions.transfer_content', $reference)
            ->assertJsonPath('data.instructions.qr_payload', BuildVietQrPayload::build('970418', '0123456789', 200000, $reference))
            ->assertJsonPath('data.support.message', fn (string $message): bool => str_contains($message, $reference));
        $this->assertDatabaseCount('payment_orders', 1);
        $this->assertSame(0, $reader->fresh()?->balance_vnd);
    }

    public function test_top_up_accepts_only_the_listed_amounts(): void
    {
        Sanctum::actingAs(User::factory()->create());

        foreach ([49000, 0, -100000, 'abc', null] as $amount) {
            $this->postJson('/api/v1/payments/top-ups', ['amount_vnd' => $amount])
                ->assertUnprocessable()
                ->assertJsonPath('error.code', 'VALIDATION_ERROR');
        }

        $this->assertDatabaseCount('payment_orders', 0);
    }

    public function test_expired_or_other_readers_top_ups_are_not_reused(): void
    {
        $reader = User::factory()->create();
        PaymentOrder::factory()->topUp()->create(['user_id' => $reader->id, 'expires_at' => now()->subMinute()]);
        PaymentOrder::factory()->topUp()->create();
        Sanctum::actingAs($reader);

        $this->postJson('/api/v1/payments/top-ups', ['amount_vnd' => 100000])->assertCreated();

        $this->assertDatabaseCount('payment_orders', 3);
    }

    public function test_pending_cap_blocks_new_top_ups_but_still_returns_an_identical_one(): void
    {
        config(['payments.max_pending_orders' => 2]);
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/payments/top-ups', ['amount_vnd' => 50000])->assertCreated();
        $this->postJson('/api/v1/payments/top-ups', ['amount_vnd' => 100000])->assertCreated();

        $this->postJson('/api/v1/payments/top-ups', ['amount_vnd' => 200000])
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'TOO_MANY_PENDING_ORDERS');
        $this->postJson('/api/v1/payments/top-ups', ['amount_vnd' => 50000])->assertOk();
        $this->assertDatabaseCount('payment_orders', 2);
    }

    public function test_direct_bank_orders_for_books_and_vip_are_gone(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/payments/orders', ['product_type' => 'vip_package', 'package_code' => 'vip_1m'])
            ->assertMethodNotAllowed();

        $this->assertDatabaseCount('payment_orders', 0);
    }

    public function test_reader_lists_and_reads_only_their_own_orders(): void
    {
        $reader = User::factory()->create();
        $older = PaymentOrder::factory()->paid()->create(['user_id' => $reader->id, 'created_at' => now()->subDay()]);
        $newer = PaymentOrder::factory()->vipPackage()->create(['user_id' => $reader->id]);
        $someoneElses = PaymentOrder::factory()->create();
        Sanctum::actingAs($reader);

        $this->getJson('/api/v1/payments/orders?per_page=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.reference', $newer->reference)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.last_page', 2);
        $this->getJson('/api/v1/payments/orders?page=2&per_page=1')
            ->assertJsonPath('data.0.reference', $older->reference)
            ->assertJsonPath('data.0.instructions', null);

        $this->getJson("/api/v1/payments/orders/{$newer->reference}")
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.instructions.transfer_content', $newer->reference);
        $this->getJson("/api/v1/payments/orders/{$someoneElses->reference}")
            ->assertNotFound()
            ->assertJsonPath('error.code', 'NOT_FOUND');
        $this->getJson('/api/v1/payments/orders/TKC00000000')->assertNotFound();
    }

    public function test_cancel_closes_a_pending_order_once_and_refuses_settled_ones(): void
    {
        $reader = User::factory()->create();
        $pending = PaymentOrder::factory()->create(['user_id' => $reader->id]);
        $paid = PaymentOrder::factory()->paid()->create(['user_id' => $reader->id]);
        $someoneElses = PaymentOrder::factory()->create();
        Sanctum::actingAs($reader);

        $this->postJson("/api/v1/payments/orders/{$pending->reference}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.instructions', null)
            ->assertJsonPath('data.support.message', null);
        $cancelledAt = $pending->fresh()->cancelled_at;
        $this->assertNotNull($cancelledAt);

        $this->travel(5)->minutes();
        $this->postJson("/api/v1/payments/orders/{$pending->reference}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
        $this->assertEquals($cancelledAt, $pending->fresh()->cancelled_at);

        $this->postJson("/api/v1/payments/orders/{$paid->reference}/cancel")
            ->assertConflict()
            ->assertJsonPath('error.code', 'ORDER_NOT_CANCELLABLE');
        $this->postJson("/api/v1/payments/orders/{$someoneElses->reference}/cancel")->assertNotFound();
        $this->assertSame('paid', $paid->fresh()->status);
        $this->assertSame('pending', $someoneElses->fresh()->status);
    }

    public function test_requires_authentication_and_is_rate_limited(): void
    {
        $this->postJson('/api/v1/payments/top-ups', ['amount_vnd' => 100000])
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');

        Sanctum::actingAs(User::factory()->create());

        for ($request = 1; $request <= 10; $request++) {
            $this->postJson('/api/v1/payments/top-ups', ['amount_vnd' => 100000])
                ->assertSuccessful();
        }

        // Purchases share the bucket, so a script cannot alternate endpoints to dodge it.
        $this->postJson('/api/v1/payments/purchases', ['product_type' => 'vip_package', 'package_code' => 'vip_1m', 'request_id' => fake()->uuid()])
            ->assertTooManyRequests()
            ->assertJsonPath('error.code', 'TOO_MANY_REQUESTS');
    }
}
