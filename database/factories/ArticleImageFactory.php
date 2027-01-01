<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ArticleImage;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ArticleImage>
 */
class ArticleImageFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'owner_id' => User::factory(),
            'article_id' => null,
            'name' => bin2hex(random_bytes(8)).'.jpg',
            'mime_type' => 'image/jpeg',
            'size' => 1024,
        ];
    }
}
