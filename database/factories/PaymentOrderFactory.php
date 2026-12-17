<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Book;
use App\Models\PaymentOrder;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Defaults to a pending book order; use vipPackage() or topUp() for the other products.
 *
 * @extends Factory<PaymentOrder>
 */
class PaymentOrderFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'reference' => 'TKC'.fake()->unique()->regexify('[0-9A-HJKMNP-TV-Z]{8}'),
            'product_type' => 'book',
            'book_id' => Book::factory(),
            'vip_package_code' => null,
            'product_name' => fake()->sentence(3),
            'list_price_vnd' => 49000,
            'discount_vnd' => 0,
            'discount_reason' => null,
            'amount_vnd' => 49000,
            'vip_duration_days' => null,
            'status' => 'pending',
            'review_reason' => null,
            'refund_status' => 'none',
            'expires_at' => now()->addMinutes(30),
        ];
    }

    public function vipPackage(): static
    {
        return $this->state(fn (): array => [
            'product_type' => 'vip_package',
            'book_id' => null,
            'vip_package_code' => 'vip_1m',
            'product_name' => 'VIP 1 tháng',
            'list_price_vnd' => 69000,
            'amount_vnd' => 69000,
            'vip_duration_days' => 30,
        ]);
    }

    public function topUp(int $amountVnd = 100000): static
    {
        return $this->state(fn (): array => [
            'product_type' => 'top_up',
            'book_id' => null,
            'product_name' => 'Nạp '.number_format($amountVnd, 0, ',', '.').' ₫',
            'list_price_vnd' => $amountVnd,
            'amount_vnd' => $amountVnd,
        ]);
    }

    public function paid(): static
    {
        return $this->state(fn (): array => [
            'status' => 'paid',
            'paid_at' => now(),
        ]);
    }

    public function underReview(string $reason = 'amount_mismatch'): static
    {
        return $this->state(fn (): array => [
            'status' => 'under_review',
            'review_reason' => $reason,
        ]);
    }

    public function expired(): static
    {
        return $this->state(fn (): array => [
            'status' => 'expired',
            'expires_at' => now()->subMinute(),
        ]);
    }
}
