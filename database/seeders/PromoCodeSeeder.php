<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\PromoCode;
use Illuminate\Database\Seeder;

/**
 * Demo codes for the app: one that works, one expired, one used up. Reseeding keeps existing codes as they are.
 */
final class PromoCodeSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            return;
        }

        $live = ['starts_at' => now()->subDay(), 'ends_at' => now()->addYear()];

        foreach ([
            'DOCGIAMOI' => $live + ['percent' => 15, 'new_buyers_only' => true],
            'HETHAN' => ['percent' => 20, 'starts_at' => now()->subMonths(2), 'ends_at' => now()->subMonth()],
            'HETLUOT' => $live + ['percent' => 30, 'max_uses' => 1, 'used_count' => 1],
        ] as $code => $terms) {
            PromoCode::query()->firstOrCreate(['code' => $code], $terms);
        }
    }
}
