<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Models\BookOwnership;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin BookOwnership */
final class OwnedBookResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'book' => [
                'id' => $this->book->id,
                'slug' => $this->book->slug,
                'title' => $this->book->title,
                'access_level' => $this->book->access_level->value,
            ],
            'acquired_at' => $this->created_at?->utc()->format('Y-m-d\TH:i:s\Z'),
            // Null for a book granted by support without an order.
            'order_reference' => $this->order?->reference,
        ];
    }
}
