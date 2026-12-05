<?php

declare(strict_types=1);

namespace App\Actions\Media;

use App\BookAccessLevel;
use App\Exceptions\ContentAccessDenied;
use App\Models\Book;
use App\Models\User;
use Illuminate\Http\Request;

final class EnsureBookAccess
{
    public function forUser(Book $book, ?User $user): void
    {
        $isGranted = match ($book->access_level) {
            BookAccessLevel::Free => true,
            BookAccessLevel::Vip => $user?->hasActiveVip() === true,
            // shortcut: ownership is not checked yet, so premium is closed to everyone; PAY06 adds the ownership rule.
            BookAccessLevel::Premium => false,
        };

        if (! $isGranted) {
            throw new ContentAccessDenied;
        }
    }

    public function forSignedUrl(Book $book, Request $request): void
    {
        if ($book->access_level === BookAccessLevel::Free) {
            return;
        }

        $memberId = $request->query('member');
        $member = is_string($memberId) && ctype_digit($memberId)
            ? User::query()->find((int) $memberId)
            : null;

        $this->forUser($book, $member);
    }
}
