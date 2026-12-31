<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\SocialAccount;
use App\Models\User;
use App\SocialProvider;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SocialAccount>
 */
class SocialAccountFactory extends Factory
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
            'provider' => SocialProvider::Google,
            'provider_user_id' => fake()->unique()->numerify('####################'),
            'email' => fake()->safeEmail(),
        ];
    }

    public function facebook(): static
    {
        return $this->state(fn (array $attributes): array => [
            'provider' => SocialProvider::Facebook,
        ]);
    }
}
