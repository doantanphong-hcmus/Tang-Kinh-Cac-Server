<?php

declare(strict_types=1);

namespace Tests\Feature\Community;

use App\Models\CommunityPost;
use App\Models\CommunityPostImage;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class CommunityPostImageApiTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_authenticated_user_can_upload_image(): void
    {
        Storage::fake('community');
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/community/post-images', [
            'image' => new UploadedFile(base_path('tests/Fixtures/sample.jpg'), 'sample.jpg', 'image/jpeg', null, true),
        ])->assertCreated()
            ->assertJsonStructure(['data' => ['id', 'url', 'mime_type']]);

        $this->assertDatabaseHas('community_post_images', [
            'owner_id' => $user->id,
            'post_id' => null,
            'storage_disk' => 'community',
        ]);
    }

    public function test_other_community_writes_do_not_use_up_the_upload_limit(): void
    {
        Storage::fake('community');
        Sanctum::actingAs(User::factory()->create());
        $post = CommunityPost::factory()->published()->create();

        foreach (range(1, 10) as $attempt) {
            $this->putJson("/api/v1/community/posts/{$post->id}/like")->assertOk();
        }

        $this->postJson('/api/v1/community/post-images', [
            'image' => new UploadedFile(base_path('tests/Fixtures/sample.jpg'), 'sample.jpg', 'image/jpeg', null, true),
        ])->assertCreated();
    }

    public function test_upload_is_rejected_when_too_many_images_are_unattached(): void
    {
        Storage::fake('community');
        $user = User::factory()->create();
        CommunityPostImage::factory()->for($user, 'owner')->count(20)->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/community/post-images', [
            'image' => new UploadedFile(base_path('tests/Fixtures/sample.jpg'), 'sample.jpg', 'image/jpeg', null, true),
        ])->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['fields' => ['image']]]);
        $this->assertSame(20, CommunityPostImage::query()->where('owner_id', $user->id)->count());
    }

    public function test_upload_rejects_non_image(): void
    {
        Storage::fake('community');
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/community/post-images', [
            'image' => UploadedFile::fake()->create('document.pdf', 100, 'application/pdf'),
        ])->assertUnprocessable()
            ->assertJsonStructure(['error' => ['fields' => ['image']]]);
    }

    public function test_owner_can_download_unattached_image(): void
    {
        Storage::fake('community');
        $user = User::factory()->create();
        Storage::disk('community')->put('images/test.jpg', 'fake-jpg-bytes');
        $image = CommunityPostImage::factory()->for($user, 'owner')->create([
            'storage_path' => 'images/test.jpg',
            'size' => 15,
        ]);
        Sanctum::actingAs($user);

        $this->get(route('community.images.download', $image))->assertOk();
    }

    public function test_other_user_cannot_download_unattached_image(): void
    {
        Storage::fake('community');
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $image = CommunityPostImage::factory()->for($owner, 'owner')->create([
            'storage_path' => 'images/test.jpg',
        ]);
        Sanctum::actingAs($other);

        $this->get(route('community.images.download', $image))->assertNotFound();
    }

    public function test_owner_can_delete_unattached_image(): void
    {
        Storage::fake('community');
        $user = User::factory()->create();
        Storage::disk('community')->put('images/test.jpg', 'bytes');
        $image = CommunityPostImage::factory()->for($user, 'owner')->create([
            'storage_path' => 'images/test.jpg',
        ]);
        Sanctum::actingAs($user);

        $this->deleteJson(route('community.images.destroy', $image))->assertNoContent();
        $this->assertDatabaseMissing('community_post_images', ['id' => $image->id]);
        Storage::disk('community')->assertMissing('images/test.jpg');
    }

    public function test_image_endpoints_require_authentication(): void
    {
        $image = CommunityPostImage::factory()->create();

        $this->postJson('/api/v1/community/post-images', [])->assertUnauthorized();
        $this->get(route('community.images.download', $image))->assertUnauthorized();
        $this->deleteJson(route('community.images.destroy', $image))->assertUnauthorized();
    }

    public function test_other_user_can_download_image_of_public_post(): void
    {
        Storage::fake('community');
        $owner = User::factory()->create();
        $other = User::factory()->create();
        Storage::disk('community')->put('images/pub.jpg', 'bytes');
        $post = CommunityPost::factory()->for($owner, 'author')->published()->create();
        $image = CommunityPostImage::factory()->attachedTo($post)->create(['storage_path' => 'images/pub.jpg']);
        Sanctum::actingAs($other);

        $this->get(route('community.images.download', $image))->assertOk();
    }

    public function test_cannot_delete_image_attached_to_post(): void
    {
        Storage::fake('community');
        $author = User::factory()->create();
        $post = CommunityPost::factory()->for($author, 'author')->published()->create();
        $image = CommunityPostImage::factory()->attachedTo($post)->create();
        Sanctum::actingAs($author);

        $this->deleteJson(route('community.images.destroy', $image))->assertConflict();
        $this->assertDatabaseHas('community_post_images', ['id' => $image->id]);
    }
}
