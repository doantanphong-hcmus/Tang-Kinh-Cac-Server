<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Media\CreateSignedMediaUrl;
use App\Actions\Media\EnsureBookAccess;
use App\Actions\Media\SelectBookFile;
use App\BookAccessLevel;
use App\BookFileType;
use App\Exceptions\BookNotFound;
use App\Exceptions\EpubNotFound;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\EpubDescriptorResource;
use App\Models\Book;
use Illuminate\Http\Request;

final class EpubDescriptorController extends Controller
{
    public function __invoke(
        Request $request,
        string $book,
        EnsureBookAccess $ensureBookAccess,
        SelectBookFile $selectBookFile,
        CreateSignedMediaUrl $createSignedMediaUrl,
    ): EpubDescriptorResource {
        $bookModel = $this->findPublishedBook($book);

        $ensureBookAccess->forUser($bookModel, $request->user());

        $file = $selectBookFile->handle($bookModel, BookFileType::Epub);

        if ($file === null) {
            throw new EpubNotFound;
        }

        $expiresAt = now()->addMinutes((int) config('media.signed_url_ttl_minutes'));

        return new EpubDescriptorResource(
            resource: $file,
            downloadUrl: $createSignedMediaUrl->handle(
                $file,
                $expiresAt,
                $bookModel->access_level !== BookAccessLevel::Free ? $request->user() : null,
            ),
            expiresAt: $expiresAt,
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
