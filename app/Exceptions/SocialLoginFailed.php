<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

final class SocialLoginFailed extends RuntimeException implements ShouldntReport
{
    private function __construct(
        public readonly string $apiCode,
        public readonly int $status,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function invalidToken(): self
    {
        return new self('INVALID_SOCIAL_TOKEN', 401, 'The sign-in token is invalid or has expired.');
    }

    public static function unavailable(): self
    {
        return new self('SOCIAL_PROVIDER_UNAVAILABLE', 503, 'Sign-in with this provider is temporarily unavailable.');
    }
}
