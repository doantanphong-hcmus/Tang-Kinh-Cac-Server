<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\PaymentTransaction;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Defaults to an unprocessed incoming SePay transfer.
 *
 * @extends Factory<PaymentTransaction>
 */
class PaymentTransactionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $providerTransactionId = (string) fake()->unique()->numberBetween(1, 99_999_999);

        return [
            'provider' => 'sepay',
            'provider_transaction_id' => $providerTransactionId,
            'gateway' => 'BIDV',
            'transaction_date' => now(),
            'account_number' => '0000000000',
            'sub_account' => null,
            'transfer_type' => 'in',
            'amount_vnd' => 49000,
            'content' => 'TKC0000000A',
            'bank_reference' => null,
            'raw_payload' => ['id' => (int) $providerTransactionId],
            'matched_order_id' => null,
            'match_status' => null,
        ];
    }
}
