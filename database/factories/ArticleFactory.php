<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Article;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Article>
 */
class ArticleFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $body = fake()->paragraph(8);

        return [
            'author_id' => User::factory(),
            'title' => fake()->sentence(6),
            'subtitle' => '',
            'body' => $body,
            'plain_text' => $body,
            'excerpt' => mb_substr($body, 0, 300),
            'reading_minutes' => 1,
            'visibility' => 'public',
            'is_featured' => false,
            'published_at' => now(),
        ];
    }

    public function featured(): static
    {
        return $this->state(fn (array $attributes): array => ['is_featured' => true]);
    }

    public function private(): static
    {
        return $this->state(fn (array $attributes): array => ['visibility' => 'private']);
    }
}
