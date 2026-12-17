<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\PaymentOrder;
use App\Models\WalletEntry;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A top-up credit for a paid top-up order. It writes the ledger row only: users.balance_vnd is left alone.
 *
 * @extends Factory<WalletEntry>
 */
class WalletEntryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        // order_id comes first: Laravel resolves it to an id before the user_id closure reads it.
        return [
            'order_id' => PaymentOrder::factory()->topUp()->paid(),
            'user_id' => fn (array $attributes): int => PaymentOrder::query()->findOrFail($attributes['order_id'])->user_id,
            'type' => 'top_up',
            'amount_vnd' => 100000,
            'balance_after_vnd' => 100000,
            'refund_id' => null,
        ];
    }
}
