<?php

declare(strict_types=1);

namespace App\Actions\Media;

use App\BookFileType;
use App\Models\BookFile;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Support\Facades\URL;

final class CreateSignedMediaUrl
{
    public function handle(BookFile $file, DateTimeInterface $expiresAt, ?User $member = null): string
    {
        [$route, $parameters] = $file->type === BookFileType::Audio
            ? ['audio-tracks.stream', ['track' => $file]]
            : ['media.download', ['file' => $file]];

        if ($member !== null) {
            $parameters['member'] = $member->id;
        }

        // The signed member ID lets non-free streams re-check VIP or ownership without a bearer header.
        return URL::temporarySignedRoute($route, $expiresAt, $parameters);
    }
}
