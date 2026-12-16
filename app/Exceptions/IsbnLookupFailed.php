<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/**
 * A failed ISBN lookup. `reason` is a short internal tag for log lines and is never sent to the client.
 */
final class IsbnLookupFailed extends RuntimeException implements ShouldntReport
{
    private function __construct(
        public readonly string $apiCode,
        public readonly int $status,
        public readonly string $reason,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function invalidIsbn(): self
    {
        return new self('ISBN_INVALID', 422, 'invalid_isbn', 'The ISBN is not a valid ISBN-10 or ISBN-13.');
    }

    public static function invalidResponse(string $reason): self
    {
        return new self('ISBN_LOOKUP_INVALID_RESPONSE', 502, $reason, 'The book lookup returned an invalid result. Try again later.');
    }

    public static function unavailable(string $reason): self
    {
        return new self('ISBN_LOOKUP_UNAVAILABLE', 503, $reason, 'Book lookup is temporarily unavailable.');
    }

    public static function timeout(): self
    {
        return new self('ISBN_LOOKUP_TIMEOUT', 504, 'timeout', 'The book lookup took too long. Try again later.');
    }
}
