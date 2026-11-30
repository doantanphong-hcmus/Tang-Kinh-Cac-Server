<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\CommunityTopic;
use Illuminate\Database\Seeder;

final class CommunityTopicSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            'poetry' => 'Poetry',
            'discussion' => 'Discussion',
            'book-review' => 'Book Review',
        ] as $slug => $name) {
            CommunityTopic::query()->updateOrCreate(['slug' => $slug], ['name' => $name]);
        }
    }
}
