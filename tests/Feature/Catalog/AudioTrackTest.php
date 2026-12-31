<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\AudioVoice;
use App\Models\Book;
use App\Models\BookFile;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class AudioTrackTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_requires_authentication(): void
    {
        $book = Book::factory()->published()->create();

        $this->getJson("/api/v1/books/{$book->id}/audio-tracks")
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }

    public function test_returns_active_tracks_in_stable_order_with_signed_urls(): void
    {
        $this->travelTo('2026-11-16 12:00:00');
        $book = Book::factory()->published()->create(['slug' => 'truyen-kieu']);
        $secondTrack = BookFile::factory()->audio()->for($book)->create([
            'title' => 'Chapter 2',
            'sort_order' => 2,
            'duration_seconds' => 760,
            'size' => 18_200_000,
            'checksum_sha256' => str_repeat('b', 64),
        ]);
        $firstTrack = BookFile::factory()->audio()->for($book)->create([
            'title' => 'Phần 1',
            'sort_order' => 1,
            'duration_seconds' => 1_240,
            'size' => 20_100_000,
            'checksum_sha256' => str_repeat('a', 64),
        ]);
        BookFile::factory()->audio()->inactive()->for($book)->create(['sort_order' => 0]);
        BookFile::factory()->for($book)->create();
        $this->authenticate();

        $response = $this->getJson('/api/v1/books/truyen-kieu/audio-tracks');

        $response
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json; charset=utf-8')
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $firstTrack->id)
            ->assertJsonPath('data.0.title', 'Phần 1')
            ->assertJsonPath('data.0.voice', null)
            ->assertJsonPath('data.0.sort_order', 1)
            ->assertJsonPath('data.0.duration_seconds', 1_240)
            ->assertJsonPath('data.0.mime_type', 'audio/mpeg')
            ->assertJsonPath('data.0.size', 20_100_000)
            ->assertJsonPath('data.0.checksum_sha256', str_repeat('a', 64))
            ->assertJsonPath('data.0.expires_at', '2026-11-16T12:05:00Z')
            ->assertJsonPath('data.1.id', $secondTrack->id)
            ->assertJsonPath('data.1.expires_at', '2026-11-16T12:05:00Z')
            ->assertJsonMissingPath('data.0.original_filename')
            ->assertJsonMissingPath('data.0.storage_disk')
            ->assertJsonMissingPath('data.0.storage_path');

        $this->assertStringNotContainsString($firstTrack->storage_path, $response->getContent());
        $this->assertStringNotContainsString($secondTrack->storage_path, $response->getContent());

        foreach ($response->json('data.*') as $trackData) {
            $streamUrl = $trackData['stream_url'];
            $this->assertIsString($streamUrl);
            $this->assertTrue(URL::hasValidSignature(Request::create($streamUrl)));
            $this->assertStringContainsString("/api/v1/audio-tracks/{$trackData['id']}/stream", $streamUrl);
        }
    }

    public function test_returns_only_the_default_voice_when_no_voice_is_requested(): void
    {
        $book = Book::factory()->published()->create();
        $northMale = BookFile::factory()->voice(AudioVoice::NorthMale)->for($book)->create(['sort_order' => 1]);
        BookFile::factory()->voice(AudioVoice::SouthFemale)->for($book)->create(['sort_order' => 1]);
        BookFile::factory()->audio()->for($book)->create(['sort_order' => 1]);
        $this->authenticate();

        $this->getJson("/api/v1/books/{$book->id}/audio-tracks")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $northMale->id)
            ->assertJsonPath('data.0.voice', 'north_male');
    }

    public function test_returns_the_requested_voice_in_playback_order(): void
    {
        $book = Book::factory()->published()->create();
        BookFile::factory()->voice(AudioVoice::NorthFemale)->for($book)->create(['sort_order' => 1]);
        $second = BookFile::factory()->voice(AudioVoice::CentralMale)->for($book)->create(['sort_order' => 2]);
        $first = BookFile::factory()->voice(AudioVoice::CentralMale)->for($book)->create(['sort_order' => 1]);
        $this->authenticate();

        $this->getJson("/api/v1/books/{$book->id}/audio-tracks?voice=central_male")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $first->id)
            ->assertJsonPath('data.1.id', $second->id)
            ->assertJsonPath('data.1.voice', 'central_male');
    }

    public function test_returns_404_when_the_book_lacks_the_requested_voice(): void
    {
        $book = Book::factory()->published()->create();
        BookFile::factory()->voice(AudioVoice::NorthFemale)->for($book)->create();
        BookFile::factory()->voice(AudioVoice::SouthMale)->inactive()->for($book)->create();
        $this->authenticate();

        $this->getJson("/api/v1/books/{$book->id}/audio-tracks?voice=south_male")
            ->assertNotFound()
            ->assertJsonPath('error.code', 'AUDIOBOOK_NOT_FOUND');
    }

    public function test_rejects_an_unknown_voice(): void
    {
        $book = Book::factory()->published()->create();
        BookFile::factory()->audio()->for($book)->create();
        $this->authenticate();

        $this->getJson("/api/v1/books/{$book->id}/audio-tracks?voice=west_male")
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['fields' => ['voice']]]);
    }

    public function test_returns_403_for_vip_audiobook_tracks(): void
    {
        $book = Book::factory()->published()->vip()->create();
        BookFile::factory()->audio()->for($book)->create();
        $this->authenticate();

        $this->getJson("/api/v1/books/{$book->id}/audio-tracks")
            ->assertForbidden()
            ->assertJsonPath('error.code', 'CONTENT_ACCESS_DENIED');
    }

    public function test_returns_404_when_no_active_audio_tracks_exist(): void
    {
        $book = Book::factory()->published()->create();
        BookFile::factory()->audio()->inactive()->for($book)->create();
        $this->authenticate();

        $this->getJson("/api/v1/books/{$book->id}/audio-tracks")
            ->assertNotFound()
            ->assertJsonPath('error.code', 'AUDIOBOOK_NOT_FOUND');
    }

    public function test_returns_404_for_unpublished_book(): void
    {
        $book = Book::factory()->create();
        BookFile::factory()->audio()->for($book)->create();
        $this->authenticate();

        $this->getJson("/api/v1/books/{$book->id}/audio-tracks")
            ->assertNotFound()
            ->assertJsonPath('error.code', 'BOOK_NOT_FOUND');
    }

    private function authenticate(): void
    {
        Sanctum::actingAs(User::factory()->create());
    }
}
