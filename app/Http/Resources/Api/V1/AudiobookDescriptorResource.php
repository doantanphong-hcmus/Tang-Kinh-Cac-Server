<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\AudioVoice;
use App\Models\Book;
use App\Models\BookFile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/** @mixin Book */
final class AudiobookDescriptorResource extends JsonResource
{
    /**
     * @param  Collection<array-key, Collection<int, BookFile>>  $tracksByVoice  Active tracks keyed by voice value, '' for a human recording.
     */
    public function __construct(
        Book $resource,
        private readonly Collection $tracksByVoice,
        private readonly ?AudioVoice $defaultVoice,
    ) {
        parent::__construct($resource);
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $defaultTracks = $this->tracksByVoice[$this->defaultVoice->value ?? ''];

        return [
            'book_id' => $this->id,
            'title' => $this->title,
            // shortcut: Cover delivery is deferred until the client requires a signed cover endpoint.
            'cover_url' => null,
            'total_duration_seconds' => (int) $defaultTracks->sum('duration_seconds'),
            'track_count' => $defaultTracks->count(),
            'available' => true,
            'default_voice' => $this->defaultVoice?->value,
            'voices' => collect(AudioVoice::cases())
                ->filter(fn (AudioVoice $voice): bool => $this->tracksByVoice->has($voice->value))
                ->map(fn (AudioVoice $voice): array => [
                    'voice' => $voice->value,
                    'region' => $voice->region(),
                    'gender' => $voice->gender(),
                    'track_count' => $this->tracksByVoice[$voice->value]->count(),
                    'total_duration_seconds' => (int) $this->tracksByVoice[$voice->value]->sum('duration_seconds'),
                ])
                ->values()
                ->all(),
        ];
    }
}
