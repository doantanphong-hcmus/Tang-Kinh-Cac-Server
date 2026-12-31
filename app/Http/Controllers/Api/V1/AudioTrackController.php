<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Media\CreateSignedMediaUrl;
use App\Actions\Media\EnsureBookAccess;
use App\AudioVoice;
use App\BookAccessLevel;
use App\BookFileType;
use App\Exceptions\AudiobookNotFound;
use App\Exceptions\BookNotFound;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ListAudioTracksRequest;
use App\Http\Resources\Api\V1\AudioTrackResource;
use App\Models\Book;
use App\Models\BookFile;
use Illuminate\Http\JsonResponse;

final class AudioTrackController extends Controller
{
    public function __invoke(
        ListAudioTracksRequest $request,
        string $book,
        EnsureBookAccess $ensureBookAccess,
        CreateSignedMediaUrl $createSignedMediaUrl,
    ): JsonResponse {
        $bookModel = $this->findPublishedBook($book);

        $ensureBookAccess->forUser($bookModel, $request->user());

        $activeTracks = $bookModel->files()
            ->where('type', BookFileType::Audio->value)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $voice = $request->voice() ?? AudioVoice::firstAvailable($activeTracks->pluck('voice'));
        $tracks = $activeTracks->filter(fn (BookFile $track): bool => $track->voice === $voice)->values();

        if ($tracks->isEmpty()) {
            throw new AudiobookNotFound;
        }

        $expiresAt = now()->addMinutes((int) config('media.signed_url_ttl_minutes'));

        return response()->json([
            'data' => $tracks->map(
                fn (BookFile $track): array => (new AudioTrackResource(
                    resource: $track,
                    streamUrl: $createSignedMediaUrl->handle(
                        $track,
                        $expiresAt,
                        $bookModel->access_level !== BookAccessLevel::Free ? $request->user() : null,
                    ),
                    expiresAt: $expiresAt,
                ))->resolve($request),
            )->all(),
        ], headers: ['Content-Type' => 'application/json; charset=utf-8']);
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
