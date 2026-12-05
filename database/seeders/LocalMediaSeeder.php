<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\BookFileType;
use App\Models\Book;
use App\Models\BookFile;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class LocalMediaSeeder extends Seeder
{
    private const EPUBS = [
        ['truyen-kieu', 'epubs/truyen-kieu-v2.epub', 2],
        ['hong-lau-mong-tap-1', 'epubs/hong-lau-mong-tap-1.epub', 1],
        ['tam-quoc-dien-nghia', 'epubs/tam-quoc-dien-nghia.epub', 1],
        ['tay-du-ky', 'epubs/tay-du-ky.epub', 1],
        ['thuy-hu', 'epubs/thuy-hu.epub', 1],
    ];

    private const AUDIO_DURATIONS = [
        868, 1490, 1419, 1090, 1292, 1213,
        2810, 1011, 857, 1297, 1151, 1802,
    ];

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            return;
        }

        foreach (self::EPUBS as [$slug, $path, $version]) {
            if (! Storage::disk('media')->exists($path)) {
                continue;
            }

            $book = Book::query()->where('slug', $slug)->sole();
            $this->store($book, $path, BookFileType::Epub, $version);
        }

        $paths = [];
        foreach (self::AUDIO_DURATIONS as $index => $duration) {
            $path = sprintf('audio/truyen-kieu-part-%02d-v2.mp3', $index + 1);
            if (! Storage::disk('media')->exists($path)) {
                return;
            }
            $paths[] = $path;
        }

        $book = Book::query()->where('slug', 'truyen-kieu')->sole();
        foreach ($paths as $index => $path) {
            $this->store($book, $path, BookFileType::Audio, 2, $index + 1, self::AUDIO_DURATIONS[$index]);
        }

        $book->files()
            ->where('type', BookFileType::Audio->value)
            ->where('mime_type', 'audio/wav')
            ->update(['is_active' => false]);
    }

    private function store(
        Book $book,
        string $path,
        BookFileType $type,
        int $version,
        ?int $sortOrder = null,
        ?int $durationSeconds = null,
    ): void {
        $absolutePath = Storage::disk('media')->path($path);
        $size = filesize($absolutePath);
        $checksum = hash_file('sha256', $absolutePath);
        if ($size === false || $size === 0 || $checksum === false) {
            throw new RuntimeException("The local media file [{$path}] cannot be read.");
        }

        BookFile::query()->updateOrCreate(
            ['storage_path' => $path],
            [
                'book_id' => $book->id,
                'type' => $type,
                'title' => $sortOrder === null ? null : "Phần {$sortOrder}",
                'storage_disk' => 'media',
                'original_filename' => basename($path),
                'mime_type' => $type === BookFileType::Audio ? 'audio/mpeg' : 'application/epub+zip',
                'size' => $size,
                'checksum_sha256' => $checksum,
                'version' => $version,
                'sort_order' => $sortOrder,
                'duration_seconds' => $durationSeconds,
                'is_active' => true,
            ],
        );
    }
}
