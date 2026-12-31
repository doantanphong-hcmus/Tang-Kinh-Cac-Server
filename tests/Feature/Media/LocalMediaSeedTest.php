<?php

declare(strict_types=1);

namespace Tests\Feature\Media;

use App\AudioVoice;
use App\BookFileType;
use App\Models\Book;
use App\Models\BookFile;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class LocalMediaSeedTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_seed_restores_available_local_epubs_and_normalized_audio_without_sample_tracks(): void
    {
        Storage::fake('media');
        config()->set('seeding.demo_password_hash', null);
        $epubs = [
            'truyen-kieu' => 'epubs/truyen-kieu-v3.epub',
            'hong-lau-mong-tap-1' => 'epubs/hong-lau-mong-tap-1.epub',
            'tam-quoc-dien-nghia' => 'epubs/tam-quoc-dien-nghia.epub',
            'tay-du-ky' => 'epubs/tay-du-ky.epub',
            'thuy-hu' => 'epubs/thuy-hu.epub',
        ];
        foreach ($epubs as $path) {
            Storage::disk('media')->put($path, 'PK'.basename($path));
        }
        foreach (range(1, 12) as $part) {
            Storage::disk('media')->put(sprintf('audio/truyen-kieu-part-%02d-v2.mp3', $part), "ID3-part-{$part}");
        }

        $this->seed();
        $this->seed();

        foreach ($epubs as $slug => $path) {
            $book = Book::query()->where('slug', $slug)->sole();
            $file = $book->files()->where('storage_path', $path)->sole();
            $bytes = Storage::disk('media')->get($path);
            $this->assertSame(BookFileType::Epub, $file->type);
            $this->assertSame(strlen($bytes), $file->size);
            $this->assertSame(hash('sha256', $bytes), $file->checksum_sha256);
            $this->assertTrue($file->is_active);
        }

        $book = Book::query()->where('slug', 'truyen-kieu')->sole();
        $activeTracks = $book->files()
            ->where('type', BookFileType::Audio->value)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get();
        $this->assertCount(12, $activeTracks);
        $this->assertSame(range(1, 12), $activeTracks->pluck('sort_order')->all());
        $this->assertSame('Phần 1', $activeTracks->first()->title);
        $this->assertSame(16_300, $activeTracks->sum('duration_seconds'));
        $this->assertSame(2, BookFile::query()->where('type', BookFileType::Audio->value)->where('is_active', false)->count());
    }

    public function test_seed_registers_generated_voices_from_the_manifest_and_retires_the_human_recording(): void
    {
        Storage::fake('media');
        config()->set('seeding.demo_password_hash', null);
        foreach (range(1, 12) as $part) {
            Storage::disk('media')->put(sprintf('audio/truyen-kieu-part-%02d-v2.mp3', $part), "ID3-part-{$part}");
        }
        $tracks = [];
        foreach (['south_male', 'north_female'] as $voice) {
            foreach ([1, 2] as $part) {
                $path = "audio/tts/{$voice}/truyen-kieu-part-0{$part}.mp3";
                Storage::disk('media')->put($path, "ID3-{$voice}-{$part}");
                $tracks[] = ['voice' => $voice, 'sort_order' => $part, 'path' => $path, 'duration_seconds' => 600 + $part];
            }
        }
        Storage::disk('media')->put('audio/tts/manifest.json', json_encode(['book' => 'truyen-kieu', 'tracks' => $tracks], JSON_THROW_ON_ERROR));

        $this->seed();
        $this->seed();

        $book = Book::query()->where('slug', 'truyen-kieu')->sole();
        $activeTracks = $book->files()->where('type', BookFileType::Audio->value)->where('is_active', true)->get();
        $this->assertCount(4, $activeTracks);
        $this->assertSame(['north_female', 'south_male'], $activeTracks->pluck('voice')->map->value->unique()->sort()->values()->all());
        $northPartTwo = $activeTracks->firstWhere('storage_path', 'audio/tts/north_female/truyen-kieu-part-02.mp3');
        $this->assertSame(AudioVoice::NorthFemale, $northPartTwo->voice);
        $this->assertSame('Phần 2', $northPartTwo->title);
        $this->assertSame(602, $northPartTwo->duration_seconds);
        $this->assertSame(hash('sha256', 'ID3-north_female-2'), $northPartTwo->checksum_sha256);
        $this->assertSame(14, $book->files()->where('type', BookFileType::Audio->value)->whereNull('voice')->where('is_active', false)->count());
        Storage::disk('media')->assertExists('audio/truyen-kieu-part-01-v2.mp3');
    }

    public function test_seed_keeps_sample_audio_when_the_normalized_set_is_incomplete(): void
    {
        Storage::fake('media');
        config()->set('seeding.demo_password_hash', null);
        Storage::disk('media')->put('audio/truyen-kieu-part-01-v2.mp3', 'ID3-incomplete');

        $this->seed();

        $book = Book::query()->where('slug', 'truyen-kieu')->sole();
        $this->assertSame(2, $book->files()->where('type', BookFileType::Audio->value)->where('is_active', true)->count());
        $this->assertSame(0, $book->files()->where('mime_type', 'audio/mpeg')->count());
    }
}
