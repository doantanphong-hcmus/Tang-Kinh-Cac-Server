<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\UploadCommunityPostImageRequest;
use App\Http\Resources\Api\V1\UserResource;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Serves the avatar and the profile cover; the route's `kind` default picks which one.
 */
final class ProfileImageController extends Controller
{
    public function update(UploadCommunityPostImageRequest $request, string $kind): UserResource
    {
        $path = $request->file('image')?->store('profiles', 'community');

        if (! is_string($path)) {
            throw new RuntimeException('The image could not be stored.');
        }

        try {
            $previous = $this->replacePath($request->user(), $kind, $path);
        } catch (Throwable $exception) {
            Storage::disk('community')->delete($path);
            throw $exception;
        }

        if ($previous !== null) {
            Storage::disk('community')->delete($previous);
        }

        return UserResource::make($request->user()->refresh());
    }

    public function destroy(Request $request, string $kind): Response
    {
        $previous = $this->replacePath($request->user(), $kind, null);

        if ($previous !== null) {
            Storage::disk('community')->delete($previous);
        }

        return response()->noContent();
    }

    public function show(User $user, string $kind): StreamedResponse
    {
        $path = $user->{"{$kind}_path"};
        abort_unless($path !== null && Storage::disk('community')->exists($path), 404);

        // The URL carries a version that changes on every upload, so caching it is safe.
        return Storage::disk('community')->response($path, null, [
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Locks the row so two parallel uploads cannot both miss the file they replace.
     */
    private function replacePath(User $user, string $kind, ?string $path): ?string
    {
        return DB::transaction(function () use ($user, $kind, $path): ?string {
            $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $previous = $locked->{"{$kind}_path"};
            $locked->forceFill(["{$kind}_path" => $path])->save();

            return $previous;
        });
    }
}
