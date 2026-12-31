<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Media\EnsureBookAccess;
use App\AudioVoice;
use App\BookFileType;
use App\Exceptions\AudiobookNotFound;
use App\Exceptions\BookNotFound;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\AudiobookDescriptorResource;
use App\Models\Book;
use App\Models\BookFile;
use Illuminate\Http\Request;

final class AudiobookDescriptorController extends Controller
{
    public function __invoke(Request $request, string $book, EnsureBookAccess $ensureBookAccess): AudiobookDescriptorResource
    {
        $bookModel = $this->findPublishedBook($book);

        $ensureBookAccess->forUser($bookModel, $request->user());

        $tracks = $bookModel->files()
            ->where('type', BookFileType::Audio->value)
            ->where('is_active', true)
            ->get(['voice', 'duration_seconds']);

        if ($tracks->isEmpty()) {
            throw new AudiobookNotFound;
        }

        $tracksByVoice = $tracks->toBase()->groupBy(fn (BookFile $track): string => $track->voice->value ?? '');

        return new AudiobookDescriptorResource(
            resource: $bookModel,
            tracksByVoice: $tracksByVoice,
            defaultVoice: AudioVoice::firstAvailable($tracks->pluck('voice')),
        );
    }

    private function findPublishedBook(string $book): Book
    {
        $query = Book::query()->visibleToReaders();

        if (ctype_digit($book)) {
            $query->whereKey((int) $book);
        } else {
            $query->where('slug', $book);
        }

        return $query->first() ?? throw new BookNotFound;
    }
}
