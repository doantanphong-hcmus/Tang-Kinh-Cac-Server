<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\UploadCommunityPostImageRequest;
use App\Models\CommunityPostImage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class CommunityPostImageController extends Controller
{
    public function store(UploadCommunityPostImageRequest $request): JsonResponse
    {
        $file = $request->file('image');
        $mimeType = $file?->getMimeType();

        if ($file === null || $mimeType === null) {
            throw ValidationException::withMessages(['image' => 'The image could not be read.']);
        }

        // Orphans live until the daily prune, so without a cap one account could fill the disk.
        if (CommunityPostImage::query()->where('owner_id', $request->user()->getKey())->whereNull('post_id')->count() >= 20) {
            throw ValidationException::withMessages(['image' => 'You have too many unattached images. Attach or delete some first.']);
        }

        $path = $file->store('images', 'community');

        if (! is_string($path)) {
            throw new RuntimeException('The image could not be stored.');
        }

        try {
            $image = CommunityPostImage::query()->create([
                'owner_id' => $request->user()->getKey(),
                'post_id' => null,
                'storage_disk' => 'community',
                'storage_path' => $path,
                'mime_type' => $mimeType,
                'size' => $file->getSize(),
                'sort_order' => null,
            ]);
        } catch (Throwable $exception) {
            Storage::disk('community')->delete($path);
            throw $exception;
        }

        return response()->json(['data' => [
            'id' => $image->id,
            'url' => route('community.images.download', ['image' => $image]),
            'mime_type' => $image->mime_type,
        ]], 201);
    }

    public function download(Request $request, CommunityPostImage $image): StreamedResponse
    {
        $visible = CommunityPostImage::query()
            ->visibleTo($request->user())
            ->where('storage_disk', 'community')
            ->findOrFail($image->getKey());
        $stream = Storage::disk('community')->readStream($visible->storage_path);

        abort_unless(is_resource($stream), 404);

        $extension = match ($visible->mime_type) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };

        return response()->stream(
            function () use ($stream): void {
                try {
                    fpassthru($stream);
                } finally {
                    fclose($stream);
                }
            },
            200,
            [
                'Content-Type' => $visible->mime_type,
                'Content-Length' => (string) $visible->size,
                'Content-Disposition' => 'inline; filename="image-'.$visible->id.'.'.$extension.'"',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    public function destroy(Request $request, CommunityPostImage $image): Response
    {
        $owned = CommunityPostImage::query()
            ->where('owner_id', $request->user()->getKey())
            ->where('storage_disk', 'community')
            ->findOrFail($image->getKey());
        abort_if($owned->post_id !== null, 409);

        $owned->delete();
        Storage::disk('community')->delete($owned->storage_path);

        return response()->noContent();
    }
}
