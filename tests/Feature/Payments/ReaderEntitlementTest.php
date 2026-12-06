<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Models\Book;
use App\Models\BookOwnership;
use App\Models\PaymentOrder;
use App\Models\User;
use App\Models\VipPeriod;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class ReaderEntitlementTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_library_lists_only_the_readers_live_ownerships(): void
    {
        $reader = User::factory()->create();
        $order = PaymentOrder::factory()->paid()->create(['user_id' => $reader->id]);
        $owned = BookOwnership::factory()->create(['user_id' => $reader->id, 'book_id' => $order->book_id, 'order_id' => $order->id]);
        BookOwnership::factory()->create(['user_id' => $reader->id, 'revoked_at' => now()]);
        BookOwnership::factory()->create();
        Sanctum::actingAs($reader);

        $this->getJson('/api/v1/me/library')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.book.id', $owned->book_id)
            ->assertJsonPath('data.0.order_reference', $order->reference)
            ->assertJsonPath('meta.total', 1);
    }

    public function test_membership_shows_expiry_and_periods_newest_first(): void
    {
        $this->freezeSecond();
        $reader = User::factory()->create();
        $reader->vip_expires_at = now()->addDays(60);
        $reader->save();
        $first = VipPeriod::factory()->create(['user_id' => $reader->id, 'starts_at' => now(), 'ends_at' => now()->addDays(30)]);
        $second = VipPeriod::factory()->create(['user_id' => $reader->id, 'starts_at' => now()->addDays(30), 'ends_at' => now()->addDays(60)]);
        VipPeriod::factory()->create();
        Sanctum::actingAs($reader);

        $this->getJson('/api/v1/me/membership')
            ->assertOk()
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.expires_at', now()->addDays(60)->utc()->format('Y-m-d\TH:i:s\Z'))
            ->assertJsonCount(2, 'data.periods')
            ->assertJsonPath('data.periods.0.order_reference', $second->order->reference)
            ->assertJsonPath('data.periods.1.order_reference', $first->order->reference)
            ->assertJsonPath('data.periods.0.package_code', $second->order->vip_package_code);
    }

    public function test_membership_of_a_reader_who_never_bought_vip(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/me/membership')
            ->assertOk()
            ->assertExactJson(['data' => ['is_active' => false, 'expires_at' => null, 'periods' => []]]);
    }

    public function test_order_shows_what_it_granted(): void
    {
        $reader = User::factory()->create();
        $bookOrder = PaymentOrder::factory()->paid()->create(['user_id' => $reader->id]);
        BookOwnership::factory()->create(['user_id' => $reader->id, 'book_id' => $bookOrder->book_id, 'order_id' => $bookOrder->id]);
        $vip = VipPeriod::factory()->create(['user_id' => $reader->id]);
        $pending = PaymentOrder::factory()->create(['user_id' => $reader->id]);
        Sanctum::actingAs($reader);

        $this->getJson("/api/v1/payments/orders/{$bookOrder->reference}")
            ->assertJsonPath('data.fulfilment.type', 'book_ownership')
            ->assertJsonPath('data.fulfilment.book_id', $bookOrder->book_id);
        $this->getJson("/api/v1/payments/orders/{$vip->order->reference}")
            ->assertJsonPath('data.fulfilment.type', 'vip_period')
            ->assertJsonPath('data.fulfilment.ends_at', $vip->ends_at->utc()->format('Y-m-d\TH:i:s\Z'));
        $this->getJson("/api/v1/payments/orders/{$pending->reference}")
            ->assertJsonPath('data.fulfilment', null);
    }

    public function test_entitlements_require_sign_in(): void
    {
        $this->getJson('/api/v1/me/library')->assertUnauthorized();
        $this->getJson('/api/v1/me/membership')->assertUnauthorized();
    }

    public function test_query_counts_do_not_grow_with_page_size(): void
    {
        $reader = User::factory()->create();
        foreach (Book::factory()->count(10)->create() as $book) {
            $order = PaymentOrder::factory()->paid()->create(['user_id' => $reader->id, 'book_id' => $book->id]);
            BookOwnership::factory()->create(['user_id' => $reader->id, 'book_id' => $book->id, 'order_id' => $order->id]);
        }
        VipPeriod::factory()->count(5)->create(['user_id' => $reader->id]);
        Sanctum::actingAs($reader);

        $this->expectsDatabaseQueryCount(4 + 2 + 5);

        $this->getJson('/api/v1/me/library?per_page=20')->assertJsonCount(10, 'data');
        $this->getJson('/api/v1/me/membership')->assertJsonCount(5, 'data.periods');
        $this->getJson('/api/v1/payments/orders?per_page=20')->assertJsonCount(15, 'data');
    }
}
