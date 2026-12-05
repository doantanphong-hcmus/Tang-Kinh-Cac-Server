<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Book;
use App\Models\BookOwnership;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Defaults to a live ownership granted without an order.
 *
 * @extends Factory<BookOwnership>
 */
class BookOwnershipFactory extends Factory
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
            'book_id' => Book::factory(),
            'order_id' => null,
            'revoked_at' => null,
            'revoked_by_refund_id' => null,
        ];
    }
}
