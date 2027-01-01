<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Article;
use App\Models\ArticleComment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ArticleComment>
 */
class ArticleCommentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'article_id' => Article::factory(),
            'author_id' => User::factory(),
            'body' => fake()->sentence(),
        ];
    }

    /** Vote totals without vote rows, the way seeded comments carry them. */
    public function votes(int $likes, int $dislikes): static
    {
        return $this->state(fn (array $attributes): array => [
            'like_count' => $likes,
            'dislike_count' => $dislikes,
            'score' => ArticleComment::wilsonScore($likes, $dislikes),
        ]);
    }
}
