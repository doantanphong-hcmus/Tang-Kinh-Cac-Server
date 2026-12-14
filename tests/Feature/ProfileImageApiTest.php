<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CommunityPost;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class ProfileImageApiTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_user_can_upload_replace_view_and_remove_avatar_and_cover(): void
    {
        Storage::fake('community');
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        foreach (['avatar', 'cover'] as $kind) {
            $first = $this->post("/api/v1/me/{$kind}", ['image' => $this->sampleImage()], ['Accept' => 'application/json'])
                ->assertOk()
                ->json("data.{$kind}_url");
            $firstPath = $user->refresh()->{"{$kind}_path"};
            Storage::disk('community')->assertExists($firstPath);

            $second = $this->post("/api/v1/me/{$kind}", ['image' => $this->sampleImage()], ['Accept' => 'application/json'])
                ->assertOk()
                ->json("data.{$kind}_url");
            $this->assertNotSame($first, $second);
            Storage::disk('community')->assertMissing($firstPath);

            $this->get($second)->assertOk()->assertHeader('Content-Type', 'image/jpeg');

            $secondPath = $user->refresh()->{"{$kind}_path"};
            $this->deleteJson("/api/v1/me/{$kind}")->assertNoContent();
            Storage::disk('community')->assertMissing($secondPath);
            $this->assertNull($user->refresh()->{"{$kind}_path"});
            $this->getJson($second)->assertNotFound();
        }
    }

    public function test_image_url_works_without_a_token_but_not_with_a_forged_signature(): void
    {
        Storage::fake('community');
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $avatarUrl = $this->post('/api/v1/me/avatar', ['image' => $this->sampleImage()], ['Accept' => 'application/json'])
            ->json('data.avatar_url');
        $this->app['auth']->forgetGuards();
        $this->assertSame($avatarUrl, $user->refresh()->profileImageUrl('avatar'), 'The link must stay the same until the next upload.');

        $this->get($avatarUrl)->assertOk();
        $this->get(str_replace(url('/'), 'https://new-tunnel.trycloudflare.com', $avatarUrl))->assertOk();
        $this->getJson("/api/v1/users/{$user->id}/avatar")->assertForbidden()
            ->assertJsonPath('error.code', 'INVALID_MEDIA_SIGNATURE');
        $this->getJson(str_replace("users/{$user->id}/avatar", "users/{$user->id}/cover", $avatarUrl))->assertForbidden();
    }

    public function test_avatar_appears_on_community_profile_and_posts(): void
    {
        Storage::fake('community');
        $author = User::factory()->create();
        CommunityPost::factory()->published()->for($author, 'author')->create();
        Sanctum::actingAs($author);
        $avatarUrl = $this->post('/api/v1/me/avatar', ['image' => $this->sampleImage()], ['Accept' => 'application/json'])
            ->json('data.avatar_url');

        Sanctum::actingAs(User::factory()->create());

        $this->getJson("/api/v1/community/users/{$author->id}")
            ->assertJsonPath('data.avatar_url', $avatarUrl)
            ->assertJsonPath('data.cover_url', null);
        $this->getJson("/api/v1/community/users/{$author->id}/posts")
            ->assertJsonPath('data.0.author.avatar_url', $avatarUrl);
        $this->get($avatarUrl)->assertOk();
    }

    public function test_upload_rejects_non_image_and_guests(): void
    {
        Storage::fake('community');

        $this->postJson('/api/v1/me/avatar')->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/me/cover', [
            'image' => UploadedFile::fake()->create('document.pdf', 100, 'application/pdf'),
        ])->assertUnprocessable()
            ->assertJsonStructure(['error' => ['fields' => ['image']]]);
    }

    private function sampleImage(): UploadedFile
    {
        return new UploadedFile(base_path('tests/Fixtures/sample.jpg'), 'sample.jpg', 'image/jpeg', null, true);
    }
}
