<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Models\CommunityNotification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CommunityNotification */
final class CommunityNotificationResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isAvailable = $this->isAvailable();

        return [
            'id' => $this->id,
            'type' => $this->type,
            'actor' => $this->actor === null ? null : [
                'id' => $this->actor->id,
                'username' => $this->actor->username,
                'full_name' => $this->actor->full_name,
                'avatar_url' => $this->actor->profileImageUrl('avatar'),
            ],
            'post_id' => $isAvailable ? $this->post_id : null,
            'comment_id' => $isAvailable ? $this->comment_id : null,
            'is_available' => $isAvailable,
            'created_at' => $this->created_at?->toISOString(),
            'read_at' => $this->read_at?->toISOString(),
        ];
    }
}
