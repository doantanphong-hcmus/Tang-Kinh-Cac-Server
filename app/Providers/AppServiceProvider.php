<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        JsonResource::wrap('data');

        RateLimiter::for('register', function (Request $request): Limit {
            $email = $request->input('email');
            $normalizedEmail = is_string($email) ? Str::lower(trim($email)) : '';

            return Limit::perMinute(5)->by(hash('sha256', $normalizedEmail.'|'.$request->ip()));
        });

        RateLimiter::for('login', function (Request $request): Limit {
            $email = $request->input('email');
            $normalizedEmail = is_string($email) ? Str::lower(trim($email)) : '';

            return Limit::perMinute(5)
                ->by(hash('sha256', $normalizedEmail.'|'.$request->ip()))
                ->after(fn ($response): bool => $response->getStatusCode() === 401);
        });

        // Only quotes that try a code are limited, so nobody can guess codes and plain price checks stay free.
        RateLimiter::for('promo-quote', fn (Request $request): Limit => $request->filled('promo_code')
            ? Limit::perMinute(10)->by($request->user()?->getAuthIdentifier())
            : Limit::none());
    }
}
