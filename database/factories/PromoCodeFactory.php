<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\PromoCode;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Defaults to a live 15% code for every book and every reader, with no usage limit.
 *
 * @extends Factory<PromoCode>
 */
class PromoCodeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->regexify('[A-Z]{8}'),
            'percent' => 15,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
            'is_active' => true,
            'new_buyers_only' => false,
            'max_uses' => null,
            'used_count' => 0,
        ];
    }

    public function expired(): static
    {
        return $this->state(fn (): array => ['starts_at' => now()->subMonth(), 'ends_at' => now()->subDay()]);
    }

    public function usedUp(): static
    {
        return $this->state(fn (): array => ['max_uses' => 1, 'used_count' => 1]);
    }
}
