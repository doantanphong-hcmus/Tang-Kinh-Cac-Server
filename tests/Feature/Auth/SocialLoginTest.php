<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\SocialAccount;
use App\Models\User;
use App\SocialProvider;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SocialLoginTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.google.client_id' => 'web-client.apps.googleusercontent.com',
            'services.facebook.app_id' => '1234567890',
            'services.facebook.app_secret' => 'facebook-secret',
        ]);
        Http::preventStrayRequests();
    }

    public function test_first_google_sign_in_creates_a_passwordless_user(): void
    {
        $this->fakeGoogle(['email' => 'Phong@Gmail.com', 'name' => 'Đoàn Tấn Phong']);

        $response = $this->signIn('google')->assertOk();

        $user = User::query()->sole();
        $this->assertSame('Bearer', $response->json('data.token_type'));
        $this->assertSame($user->id, $user->tokens()->sole()->tokenable_id);
        $response->assertJsonPath('data.user.full_name', 'Đoàn Tấn Phong')
            ->assertJsonPath('data.user.username', 'doantanphong')
            ->assertJsonPath('data.user.email', 'phong@gmail.com')
            ->assertJsonPath('data.user.birth_date', null)
            ->assertJsonPath('data.user.phone_number', null)
            ->assertJsonPath('data.user.role', 'reader');
        $this->assertNull($user->password);
        $this->assertNotNull($user->email_verified_at);
        $this->assertDatabaseHas('social_accounts', ['user_id' => $user->id, 'provider' => 'google', 'provider_user_id' => 'google-sub-1']);

        $this->postJson('/api/v1/auth/login', ['email' => 'phong@gmail.com', 'password' => 'password', 'device_name' => 'Pixel'])
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'INVALID_CREDENTIALS');
    }

    public function test_verified_google_email_signs_into_the_existing_password_account(): void
    {
        $existing = User::factory()->create(['email' => 'reader@example.com']);
        $this->fakeGoogle(['email' => 'Reader@Example.com']);

        $this->signIn('google')->assertOk()->assertJsonPath('data.user.id', $existing->id);
        $this->signIn('google')->assertOk()->assertJsonPath('data.user.id', $existing->id);

        $this->assertSame(1, User::query()->count());
        $this->assertSame(1, $existing->socialAccounts()->count());
        $this->postJson('/api/v1/auth/login', ['email' => 'reader@example.com', 'password' => 'password', 'device_name' => 'Pixel'])
            ->assertOk();
    }

    public function test_unverified_google_email_never_joins_an_existing_account(): void
    {
        $existing = User::factory()->create(['email' => 'reader@example.com']);
        $this->fakeGoogle(['email' => 'reader@example.com', 'email_verified' => 'false']);

        $response = $this->signIn('google')->assertOk();

        $this->assertNotSame($existing->id, $response->json('data.user.id'));
        $response->assertJsonPath('data.user.email', null);
    }

    public function test_facebook_never_joins_by_email_and_keeps_its_own_account(): void
    {
        $existing = User::factory()->create(['email' => 'reader@example.com']);
        $this->fakeFacebook(['email' => 'reader@example.com', 'name' => 'Mai Anh']);

        $first = $this->signIn('facebook')->assertOk();
        $second = $this->signIn('facebook')->assertOk();

        $userId = $first->json('data.user.id');
        $this->assertNotSame($existing->id, $userId);
        $this->assertSame($userId, $second->json('data.user.id'));
        $first->assertJsonPath('data.user.email', null)->assertJsonPath('data.user.username', 'maianh');
        $this->assertDatabaseHas('social_accounts', ['user_id' => $userId, 'provider' => 'facebook', 'email' => 'reader@example.com']);
        $this->assertSame(2, User::query()->count());

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://graph.facebook.com/me')
            && $request['appsecret_proof'] === hash_hmac('sha256', 'provider-token', 'facebook-secret'));
    }

    public function test_a_taken_username_gets_a_numeric_suffix(): void
    {
        User::factory()->create(['username' => 'maianh', 'username_normalized' => 'maianh']);
        $this->fakeFacebook(['name' => 'Mai Anh']);

        $username = $this->signIn('facebook')->assertOk()->json('data.user.username');

        $this->assertMatchesRegularExpression('/^maianh\d{6}$/', $username);
    }

    public function test_rejects_google_tokens_issued_for_another_client(): void
    {
        $this->fakeGoogle(['aud' => 'someone-else.apps.googleusercontent.com']);

        $this->signIn('google')->assertUnauthorized()->assertJsonPath('error.code', 'INVALID_SOCIAL_TOKEN');
        $this->assertSame(0, User::query()->count());
    }

    public function test_rejects_expired_or_forged_google_tokens(): void
    {
        Http::fake(['oauth2.googleapis.com/*' => Http::response(['error' => 'invalid_token'], 400)]);

        $this->signIn('google')->assertUnauthorized()->assertJsonPath('error.code', 'INVALID_SOCIAL_TOKEN');
    }

    public function test_rejects_facebook_tokens_of_another_app_or_invalid_ones(): void
    {
        Http::fake(['graph.facebook.com/debug_token*' => Http::sequence()
            ->push(['data' => ['is_valid' => true, 'app_id' => '999', 'user_id' => 'fb-1']])
            ->push(['data' => ['is_valid' => false, 'app_id' => '1234567890']]),
        ]);

        $this->signIn('facebook')->assertUnauthorized()->assertJsonPath('error.code', 'INVALID_SOCIAL_TOKEN');
        $this->signIn('facebook')->assertUnauthorized()->assertJsonPath('error.code', 'INVALID_SOCIAL_TOKEN');
        Http::assertSentCount(2);
    }

    public function test_reports_an_unavailable_provider_as_503(): void
    {
        Http::fake(['oauth2.googleapis.com/*' => Http::response('', 500), 'graph.facebook.com/*' => Http::failedConnection()]);

        $this->signIn('google')->assertServiceUnavailable()->assertJsonPath('error.code', 'SOCIAL_PROVIDER_UNAVAILABLE');
        $this->signIn('facebook')->assertServiceUnavailable()->assertJsonPath('error.code', 'SOCIAL_PROVIDER_UNAVAILABLE');

        config(['services.google.client_id' => null]);
        $this->signIn('google')->assertServiceUnavailable()->assertJsonPath('error.code', 'SOCIAL_PROVIDER_UNAVAILABLE');
    }

    public function test_validates_the_request_and_the_provider(): void
    {
        $this->postJson('/api/v1/auth/social/google', ['device_name' => 'Pixel'])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonValidationErrors(['token'], 'error.fields');

        $this->signIn('twitter')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_deleting_a_user_removes_its_social_accounts(): void
    {
        $account = SocialAccount::factory()->facebook()->create();

        $account->user->delete();

        $this->assertSame(0, SocialAccount::query()->count());
        $this->assertSame(SocialProvider::Facebook, $account->provider);
    }

    private function signIn(string $provider): TestResponse
    {
        return $this->postJson("/api/v1/auth/social/{$provider}", ['token' => 'provider-token', 'device_name' => ' Pixel 9 ']);
    }

    /**
     * @param  array<string, string>  $claims
     */
    private function fakeGoogle(array $claims = []): void
    {
        Http::fake(['oauth2.googleapis.com/tokeninfo*' => Http::response([
            'iss' => 'https://accounts.google.com',
            'aud' => 'web-client.apps.googleusercontent.com',
            'sub' => 'google-sub-1',
            'email' => 'reader@gmail.com',
            'email_verified' => 'true',
            'name' => 'Nguyen Van An',
            ...$claims,
        ])]);
    }

    /**
     * @param  array<string, string>  $profile
     */
    private function fakeFacebook(array $profile = []): void
    {
        Http::fake([
            'graph.facebook.com/debug_token*' => Http::response(['data' => ['is_valid' => true, 'app_id' => '1234567890', 'user_id' => 'fb-1']]),
            'graph.facebook.com/me*' => Http::response(['id' => 'fb-1', 'name' => 'Nguyen Van An', ...$profile]),
        ]);
    }
}
