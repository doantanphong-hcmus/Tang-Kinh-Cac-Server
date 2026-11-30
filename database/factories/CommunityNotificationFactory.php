<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\CommunityNotification;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CommunityNotification>
 */
class CommunityNotificationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'recipient_id' => User::factory(),
            'actor_id' => User::factory(),
            'type' => 'follow',
            'post_id' => null,
            'comment_id' => null,
            'read_at' => null,
        ];
    }
}
