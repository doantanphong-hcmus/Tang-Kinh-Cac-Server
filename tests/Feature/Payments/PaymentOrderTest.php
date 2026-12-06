<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Actions\Payments\BuildVietQrPayload;
use App\Http\Resources\Api\V1\PaymentOrderResource;
use App\Models\Book;
use App\Models\BookOwnership;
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

    public function test_kill_switch_blocks_new_orders(): void
    {
        config(['payments.checkout_enabled' => false]);
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/payments/orders', ['product_type' => 'vip_package', 'package_code' => 'vip_1m'])
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'CHECKOUT_DISABLED');

        $this->assertDatabaseCount('payment_orders', 0);
    }

    public function test_order_freezes_the_vip_discounted_quote_and_a_repeat_returns_the_same_order(): void
    {
        $this->freezeSecond();
        $book = Book::factory()->published()->vip()->create(['price_vnd' => 49000]);
        $reader = User::factory()->vip()->create();
        Sanctum::actingAs($reader);
        $body = ['product_type' => 'book', 'book_id' => $book->id, 'amount_vnd' => 1];

        $reference = $this->postJson('/api/v1/payments/orders', $body)
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.product.book.id', $book->id)
            ->assertJsonPath('data.list_price_vnd', 49000)
            ->assertJsonPath('data.discount_vnd', 4900)
            ->assertJsonPath('data.amount_vnd', 44100)
            ->assertJsonPath('data.expires_at', now()->addMinutes(30)->utc()->format('Y-m-d\TH:i:s\Z'))
            ->assertJsonPath('data.paid_at', null)
            ->json('data.reference');

        $this->assertMatchesRegularExpression('/^TKC[0-9A-HJKMNP-TV-Z]{8}$/', $reference);
        $this->postJson('/api/v1/payments/orders', $body)
            ->assertJsonPath('data.expires_at', now()->addMinutes(30)->utc()->format('Y-m-d\TH:i:s\Z'))
            ->assertJsonPath('data.instructions.account_number', '0123456789')
            ->assertJsonPath('data.instructions.amount_vnd', 44100)
            ->assertJsonPath('data.instructions.transfer_content', $reference)
            ->assertJsonPath('data.instructions.qr_payload', BuildVietQrPayload::build('970418', '0123456789', 44100, $reference));
        $this->assertStringContainsString($reference, $this->postJson('/api/v1/payments/orders', $body)->json('data.support.message'));

        // A later price change never alters an existing order (requirement §3).
        $book->update(['price_vnd' => 99000]);

        $this->postJson('/api/v1/payments/orders', $body)
            ->assertOk()
            ->assertJsonPath('data.reference', $reference)
            ->assertJsonPath('data.amount_vnd', 44100);
        $this->assertDatabaseCount('payment_orders', 1);
        $this->assertDatabaseHas('payment_orders', [
            'reference' => $reference,
            'user_id' => $reader->id,
            'discount_reason' => 'vip_member',
            'amount_vnd' => 44100,
        ]);
    }

    public function test_expired_or_other_readers_orders_are_not_reused(): void
    {
        $reader = User::factory()->create();
        PaymentOrder::factory()->vipPackage()->create([
            'user_id' => $reader->id,
            'expires_at' => now()->subMinute(),
        ]);
        PaymentOrder::factory()->vipPackage()->create();
        Sanctum::actingAs($reader);

        $this->postJson('/api/v1/payments/orders', ['product_type' => 'vip_package', 'package_code' => 'vip_1m'])
            ->assertCreated()
            ->assertJsonPath('data.product.vip_package.code', 'vip_1m')
            ->assertJsonPath('data.vip_duration_days', 30);

        $this->assertDatabaseCount('payment_orders', 3);
    }

    public function test_pending_cap_blocks_new_products_but_still_returns_an_identical_order(): void
    {
        config(['payments.max_pending_orders' => 2]);
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/payments/orders', ['product_type' => 'vip_package', 'package_code' => 'vip_1m'])->assertCreated();
        $this->postJson('/api/v1/payments/orders', ['product_type' => 'vip_package', 'package_code' => 'vip_3m'])->assertCreated();

        $this->postJson('/api/v1/payments/orders', ['product_type' => 'vip_package', 'package_code' => 'vip_1y'])
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'TOO_MANY_PENDING_ORDERS');
        $this->postJson('/api/v1/payments/orders', ['product_type' => 'vip_package', 'package_code' => 'vip_1m'])
            ->assertOk();
        $this->assertDatabaseCount('payment_orders', 2);
    }

    public function test_rejected_products_create_no_order(): void
    {
        $reader = User::factory()->create();
        $owned = Book::factory()->published()->premium()->create();
        BookOwnership::factory()->for($reader)->for($owned)->create();
        $cases = [
            [['product_type' => 'book', 'book_id' => $owned->id], 409, 'BOOK_ALREADY_OWNED'],
            [['product_type' => 'book', 'book_id' => Book::factory()->published()->create()->id], 422, 'BOOK_NOT_PURCHASABLE'],
            [['product_type' => 'book', 'book_id' => Book::factory()->premium()->create()->id], 404, 'BOOK_NOT_FOUND'],
            [['product_type' => 'vip_package', 'package_code' => 'vip_forever'], 404, 'VIP_PACKAGE_NOT_FOUND'],
            [['product_type' => 'book'], 422, 'VALIDATION_ERROR'],
        ];
        Sanctum::actingAs($reader);

        foreach ($cases as [$body, $status, $code]) {
            $this->postJson('/api/v1/payments/orders', $body)
                ->assertStatus($status)
                ->assertJsonPath('error.code', $code);
        }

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
        $this->postJson('/api/v1/payments/orders', ['product_type' => 'vip_package', 'package_code' => 'vip_1m'])
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');

        Sanctum::actingAs(User::factory()->create());

        for ($request = 1; $request <= 10; $request++) {
            $this->postJson('/api/v1/payments/orders', ['product_type' => 'vip_package', 'package_code' => 'vip_1m'])
                ->assertSuccessful();
        }

        $this->postJson('/api/v1/payments/orders', ['product_type' => 'vip_package', 'package_code' => 'vip_1m'])
            ->assertTooManyRequests()
            ->assertJsonPath('error.code', 'TOO_MANY_REQUESTS');
    }
}
