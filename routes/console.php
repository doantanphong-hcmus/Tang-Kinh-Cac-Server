<?php

declare(strict_types=1);

use App\Models\CommunityPostImage;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('community:prune-images', function (): void {
    $cutoff = now()->subDay();

    CommunityPostImage::query()
        ->whereNull('post_id')
        ->where('created_at', '<', $cutoff)
        ->chunkById(100, function ($images) use ($cutoff): void {
            foreach ($images as $image) {
                DB::transaction(function () use ($image, $cutoff): void {
                    $stale = CommunityPostImage::query()
                        ->whereKey($image->id)
                        ->whereNull('post_id')
                        ->where('created_at', '<', $cutoff)
                        ->lockForUpdate()
                        ->first();

                    if ($stale !== null) {
                        Storage::disk('community')->delete($stale->storage_path);
                        $stale->delete();
                    }
                });
            }
        });

    foreach (Storage::disk('community')->files('images') as $path) {
        if (Storage::disk('community')->lastModified($path) < $cutoff->timestamp
            && ! CommunityPostImage::query()->where('storage_disk', 'community')->where('storage_path', $path)->exists()) {
            Storage::disk('community')->delete($path);
        }
    }
})->purpose('Remove unattached community uploads older than one day');

Schedule::command('community:prune-images')->daily();
