<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Media\CreateSignedMediaUrl;
use App\Models\Book;
use App\Models\BookFile;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class VipContentAccessTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_only_vip_members_receive_a_vip_epub_and_its_signed_download(): void
    {
        Storage::fake('media');
        $book = Book::factory()->published()->vip()->create();
        $bytes = "PK\x03\x04vip-epub";
        $file = BookFile::factory()->for($book)->create([
            'storage_path' => 'books/vip.epub',
            'size' => strlen($bytes),
            'checksum_sha256' => hash('sha256', $bytes),
        ]);
        Storage::disk('media')->put($file->storage_path, $bytes);
        $standard = User::factory()->create();
        $vip = User::factory()->vip()->create();

        Sanctum::actingAs($standard);
        $this->getJson("/api/v1/books/{$book->id}/epub")
            ->assertForbidden()
            ->assertJsonPath('error.code', 'CONTENT_ACCESS_DENIED');

        Sanctum::actingAs($vip);
        $descriptor = $this->getJson("/api/v1/books/{$book->id}/epub")
            ->assertOk()
            ->assertJsonPath('data.file_id', $file->id);
        $url = $descriptor->json('data.download_url');
        $this->assertStringContainsString("member={$vip->id}", $url);
        $this->get($url)->assertOk()->assertStreamedContent($bytes);

        $vip->vip_expires_at = now()->subMinute();
        $vip->save();
        $this->getJson($url)
            ->assertForbidden()
            ->assertJsonPath('error.code', 'CONTENT_ACCESS_DENIED');
    }

    public function test_premium_book_is_closed_even_to_vip_members_until_ownership_exists(): void
    {
        $book = Book::factory()->published()->premium()->create();
        BookFile::factory()->for($book)->create();

        Sanctum::actingAs(User::factory()->vip()->create());

        $this->getJson("/api/v1/books/{$book->id}/epub")
            ->assertForbidden()
            ->assertJsonPath('error.code', 'CONTENT_ACCESS_DENIED');
    }

    public function test_only_vip_members_receive_vip_audiobook_tracks_and_their_streams(): void
    {
        Storage::fake('media');
        $book = Book::factory()->published()->vip()->create();
        $track = BookFile::factory()->audio()->for($book)->create([
            'storage_path' => 'audio/vip.mp3',
            'size' => 10,
            'checksum_sha256' => hash('sha256', '0123456789'),
        ]);
        Storage::disk('media')->put($track->storage_path, '0123456789');
        $standard = User::factory()->create();
        $vip = User::factory()->vip()->create();

        Sanctum::actingAs($standard);
        foreach (['audiobook', 'audio-tracks'] as $endpoint) {
            $this->getJson("/api/v1/books/{$book->id}/{$endpoint}")
                ->assertForbidden()
                ->assertJsonPath('error.code', 'CONTENT_ACCESS_DENIED');
        }

        Sanctum::actingAs($vip);
        $this->getJson("/api/v1/books/{$book->id}/audiobook")
            ->assertOk()
            ->assertJsonPath('data.track_count', 1);
        $response = $this->getJson("/api/v1/books/{$book->id}/audio-tracks")
            ->assertOk()
            ->assertJsonPath('data.0.id', $track->id);
        $url = $response->json('data.0.stream_url');
        $this->assertStringContainsString("member={$vip->id}", $url);
        $this->getJson(str_replace("member={$vip->id}", "member={$standard->id}", $url))
            ->assertForbidden()
            ->assertJsonPath('error.code', 'INVALID_MEDIA_SIGNATURE');
        $this->withHeader('Range', 'bytes=2-5')->get($url)
            ->assertStatus(206)
            ->assertStreamedContent('2345');

        $normalMemberUrl = app(CreateSignedMediaUrl::class)->handle($track, now()->addMinutes(5), $standard);
        $this->getJson($normalMemberUrl)
            ->assertForbidden()
            ->assertJsonPath('error.code', 'CONTENT_ACCESS_DENIED');

        $vip->vip_expires_at = now()->subMinute();
        $vip->save();
        $this->getJson($url)
            ->assertForbidden()
            ->assertJsonPath('error.code', 'CONTENT_ACCESS_DENIED');
    }
}
