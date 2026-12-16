<?php

declare(strict_types=1);

namespace Tests\Feature\Books;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class IsbnLookupTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['services.tavily.key' => 'tvly-test-key', 'services.gemini.key' => 'gemini-test-key']);
    }

    public function test_requires_authentication(): void
    {
        $this->postJson('/api/v1/books/isbn-lookup', ['isbn' => '9780306406157'])
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }

    public function test_rejects_invalid_isbns_without_calling_gemini(): void
    {
        Sanctum::actingAs(User::factory()->create());

        foreach ([null, '', ['9780306406157'], '9780306406158', '030640615X', '97803064061', '9771234567003', '0-306-40615-2a'] as $isbn) {
            $this->postJson('/api/v1/books/isbn-lookup', ['isbn' => $isbn])
                ->assertUnprocessable()
                ->assertJsonPath('error.code', 'ISBN_INVALID')
                ->assertHeader('X-Request-ID');
        }

        Http::assertNothingSent();
    }

    public function test_accepts_spaced_hyphenated_and_lowercase_x_isbns(): void
    {
        Sanctum::actingAs(User::factory()->create());
        // A failing search ends each lookup early; the point here is the ISBN the provider receives.
        Http::fake(['api.tavily.com/*' => Http::response([], 500)]);

        foreach (['978-0-306-40615-7' => '9780306406157', ' 978 0306 406157 ' => '9780306406157', '0-306-40615-2' => '0306406152', '0-8044-2957-x' => '080442957X'] as $isbn => $normalized) {
            $this->postJson('/api/v1/books/isbn-lookup', ['isbn' => $isbn])
                ->assertStatus(503)
                ->assertJsonPath('error.code', 'ISBN_LOOKUP_UNAVAILABLE');

            Http::assertSent(fn (Request $request): bool => $request['query'] === "ISBN {$normalized}");
        }
    }

    public function test_sixth_accepted_lookup_in_a_minute_is_limited_and_invalid_isbns_do_not_count(): void
    {
        $reader = User::factory()->create();
        Sanctum::actingAs($reader);
        Http::fake(['api.tavily.com/*' => Http::response([], 500)]);

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->postJson('/api/v1/books/isbn-lookup', ['isbn' => 'not-an-isbn'])->assertUnprocessable();
        }

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/v1/books/isbn-lookup', ['isbn' => '9780306406157'])->assertStatus(503);
        }

        $this->postJson('/api/v1/books/isbn-lookup', ['isbn' => '9780306406157'])
            ->assertTooManyRequests()
            ->assertJsonPath('error.code', 'TOO_MANY_REQUESTS')
            ->assertHeader('Retry-After');

        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/v1/books/isbn-lookup', ['isbn' => '9780306406157'])->assertStatus(503);

        $this->travel(61)->seconds();
        Sanctum::actingAs($reader);
        $this->postJson('/api/v1/books/isbn-lookup', ['isbn' => '9780306406157'])->assertStatus(503);
    }
}
