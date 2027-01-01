<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Books\LookupBookByIsbn;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IsbnLookupRequest;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\RateLimiter;

final class IsbnLookupController extends Controller
{
    /**
     * The limit sits here, after validation, because the spec counts only accepted lookups.
     */
    public function __invoke(IsbnLookupRequest $request, LookupBookByIsbn $lookupBookByIsbn): JsonResponse
    {
        // php.ini's 30 s max_execution_time (wall clock on Windows) would kill a lookup before its own 55 s deadline;
        // 0 means unlimited (CLI, tests), which must not be narrowed to 70 s for the rest of the process.
        if ((int) ini_get('max_execution_time') !== 0) {
            set_time_limit(70);
        }

        $limiterKey = 'isbn-lookup:'.$request->user()->getKey();

        // shortcut: fixed 60 s window from the first hit, not a rolling one; switch to timestamps in cache if the client insists.
        if (RateLimiter::tooManyAttempts($limiterKey, 5)) {
            throw new ThrottleRequestsException(headers: ['Retry-After' => RateLimiter::availableIn($limiterKey)]);
        }

        RateLimiter::hit($limiterKey, 60);

        return response()->json(['data' => $lookupBookByIsbn->handle($request->validated('isbn'))]);
    }
}
