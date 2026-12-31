<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Exceptions\SocialLoginFailed;
use App\Models\SocialAccount;
use App\Models\User;
use App\SocialProvider;
use App\UserRole;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Signs in with a Google ID token or a Facebook access token, creating the user on first use.
 * A verified Google email joins the existing account with that email; Facebook never joins by email.
 */
final class LoginWithSocialAccount
{
    private const TIMEOUT_SECONDS = 10;

    /**
     * @return array{user: User, token: string}
     */
    public function handle(SocialProvider $provider, #[\SensitiveParameter] string $providerToken, string $deviceName): array
    {
        $identity = match ($provider) {
            SocialProvider::Google => $this->verifyGoogle($providerToken),
            SocialProvider::Facebook => $this->verifyFacebook($providerToken),
        };

        // shortcut: two simultaneous first sign-ins of one account hit the unique index and one gets a 500; fine at demo scale.
        $user = DB::transaction(fn (): User => $this->resolveUser($provider, $identity));

        return [
            'user' => $user,
            'token' => $user->createToken($deviceName)->plainTextToken,
        ];
    }

    /**
     * @return array{id: string, name: string|null, email: string|null, email_verified: bool}
     */
    private function verifyGoogle(#[\SensitiveParameter] string $idToken): array
    {
        $clientId = $this->configured('services.google.client_id');

        // tokeninfo checks the signature and expiry; the audience and issuer are ours to check.
        $claims = $this->get('https://oauth2.googleapis.com/tokeninfo', ['id_token' => $idToken]);

        if (($claims['aud'] ?? null) !== $clientId
            || ! in_array($claims['iss'] ?? null, ['accounts.google.com', 'https://accounts.google.com'], true)
            || ! is_string($claims['sub'] ?? null)) {
            throw SocialLoginFailed::invalidToken();
        }

        $email = $claims['email'] ?? null;

        return [
            'id' => $claims['sub'],
            'name' => is_string($claims['name'] ?? null) ? $claims['name'] : null,
            'email' => is_string($email) ? Str::lower($email) : null,
            'email_verified' => in_array($claims['email_verified'] ?? null, [true, 'true'], true),
        ];
    }

    /**
     * @return array{id: string, name: string|null, email: string|null, email_verified: bool}
     */
    private function verifyFacebook(#[\SensitiveParameter] string $accessToken): array
    {
        $appId = $this->configured('services.facebook.app_id');
        $appSecret = $this->configured('services.facebook.app_secret');

        $debug = $this->get('https://graph.facebook.com/debug_token', [
            'input_token' => $accessToken,
            'access_token' => "{$appId}|{$appSecret}",
        ])['data'] ?? null;

        if (! is_array($debug) || ($debug['is_valid'] ?? false) !== true || (string) ($debug['app_id'] ?? '') !== $appId) {
            throw SocialLoginFailed::invalidToken();
        }

        $profile = $this->get('https://graph.facebook.com/me', [
            'fields' => 'id,name,email',
            'access_token' => $accessToken,
            'appsecret_proof' => hash_hmac('sha256', $accessToken, $appSecret),
        ]);

        if (! is_string($profile['id'] ?? null) || $profile['id'] !== (string) ($debug['user_id'] ?? '')) {
            throw SocialLoginFailed::invalidToken();
        }

        $email = $profile['email'] ?? null;

        return [
            'id' => $profile['id'],
            'name' => is_string($profile['name'] ?? null) ? $profile['name'] : null,
            'email' => is_string($email) ? Str::lower($email) : null,
            'email_verified' => false,
        ];
    }

    /**
     * @param  array{id: string, name: string|null, email: string|null, email_verified: bool}  $identity
     */
    private function resolveUser(SocialProvider $provider, array $identity): User
    {
        $account = SocialAccount::query()
            ->where('provider', $provider)
            ->where('provider_user_id', $identity['id'])
            ->first();

        if ($account !== null) {
            return $account->user;
        }

        $verifiedEmail = $provider === SocialProvider::Google && $identity['email_verified'] ? $identity['email'] : null;
        $user = $verifiedEmail === null ? null : User::query()->where('email', $verifiedEmail)->first();
        $user ??= $this->createUser($identity['name'], $verifiedEmail);

        $user->socialAccounts()->create([
            'provider' => $provider,
            'provider_user_id' => $identity['id'],
            'email' => $identity['email'],
        ]);

        return $user;
    }

    private function createUser(?string $name, ?string $verifiedEmail): User
    {
        $username = $this->uniqueUsername($name ?? Str::before($verifiedEmail ?? '', '@'));

        $user = new User([
            'full_name' => mb_substr(trim($name ?? ''), 0, 100) ?: 'Độc giả',
            'username' => $username,
            'username_normalized' => $username,
            'email' => $verifiedEmail,
        ]);
        $user->role = UserRole::Reader;
        $user->forceFill(['email_verified_at' => $verifiedEmail === null ? null : now()])->save();

        return $user;
    }

    /** Same alphabet and length as a registered username: [a-z0-9._], 4 to 20 characters. */
    private function uniqueUsername(string $source): string
    {
        $base = substr(Str::lower((string) preg_replace('/[^A-Za-z0-9._]/', '', Str::ascii($source))), 0, 14);
        $base = strlen($base) < 4 ? 'reader' : $base;
        $username = $base;

        while (User::query()->where('username_normalized', $username)->exists()) {
            $username = $base.random_int(100000, 999999);
        }

        return $username;
    }

    private function configured(string $key): string
    {
        $value = config($key);

        if (! is_string($value) || $value === '') {
            throw SocialLoginFailed::unavailable();
        }

        return $value;
    }

    /**
     * @param  array<string, string>  $query
     * @return array<mixed>
     */
    private function get(string $url, #[\SensitiveParameter] array $query): array
    {
        try {
            $response = Http::acceptJson()->timeout(self::TIMEOUT_SECONDS)->get($url, $query);
        } catch (ConnectionException) {
            throw SocialLoginFailed::unavailable();
        }

        if ($response->serverError()) {
            throw SocialLoginFailed::unavailable();
        }

        $body = $response->json();

        if ($response->failed() || ! is_array($body)) {
            throw SocialLoginFailed::invalidToken();
        }

        return $body;
    }
}
