<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\UploadCommunityPostImageRequest;
use App\Models\ArticleImage;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class ArticleImageController extends Controller
{
    private const MAX_UNATTACHED = 20;

    public function store(UploadCommunityPostImageRequest $request): JsonResponse
    {
        $file = $request->file('image');
        $extension = match ($file?->getMimeType()) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => throw ValidationException::withMessages(['image' => 'The image could not be read.']),
        };

        // Unattached uploads live until the daily prune, so without a cap one account could fill the disk.
        if (ArticleImage::query()->where('owner_id', $request->user()->getKey())->whereNull('article_id')->count() >= self::MAX_UNATTACHED) {
            throw ValidationException::withMessages(['image' => 'You have too many unattached images. Publish an article first.']);
        }

        $image = new ArticleImage([
            'owner_id' => $request->user()->getKey(),
            'name' => bin2hex(random_bytes(8)).'.'.$extension,
            'mime_type' => $file->getMimeType(),
            'size' => $file->getSize(),
        ]);
        Storage::disk('community')->putFileAs('articles', $file, $image->name);

        try {
            $image->save();
        } catch (Throwable $exception) {
            Storage::disk('community')->delete($image->storagePath());
            throw $exception;
        }

        return response()->json(['data' => [...$image->toPublicArray(), 'mime_type' => $image->mime_type]], 201);
    }

    /**
     * The signed link is the capability: it is handed only to the uploader until the image is in a published article.
     */
    public function show(ArticleImage $image): StreamedResponse
    {
        abort_unless(Storage::disk('community')->exists($image->storagePath()), 404);

        return Storage::disk('community')->response($image->storagePath(), $image->name, [
            'Content-Type' => $image->mime_type,
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
