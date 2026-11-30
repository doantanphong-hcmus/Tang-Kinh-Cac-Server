<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\CommunityPost;
use App\Models\CommunityPostImage;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CommunityPostImage>
 */
class CommunityPostImageFactory extends Factory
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
            'post_id' => null,
            'storage_disk' => 'community',
            'storage_path' => 'community/'.fake()->uuid().'.jpg',
            'mime_type' => 'image/jpeg',
            'size' => 1024,
            'sort_order' => null,
        ];
    }

    public function attachedTo(CommunityPost $post, int $sortOrder = 0): static
    {
        return $this->state(fn (array $attributes): array => [
            'owner_id' => $post->author_id,
            'post_id' => $post->id,
            'sort_order' => $sortOrder,
        ]);
    }
}
