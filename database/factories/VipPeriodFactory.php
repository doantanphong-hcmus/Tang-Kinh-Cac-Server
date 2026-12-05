<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\PaymentOrder;
use App\Models\User;
use App\Models\VipPeriod;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<VipPeriod>
 */
class VipPeriodFactory extends Factory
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
            'order_id' => fn (array $attributes): int => PaymentOrder::factory()->vipPackage()->paid()
                ->create(['user_id' => $attributes['user_id']])->getKey(),
            'starts_at' => now(),
            'ends_at' => now()->addDays(30),
            'revoked_at' => null,
        ];
    }
}
