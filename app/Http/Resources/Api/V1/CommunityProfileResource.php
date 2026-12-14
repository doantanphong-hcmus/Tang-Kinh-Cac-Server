<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin User */
final class CommunityProfileResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'username' => $this->username,
            'full_name' => $this->full_name,
            'avatar_url' => $this->profileImageUrl('avatar'),
            'cover_url' => $this->profileImageUrl('cover'),
            'follower_count' => (int) ($this->follower_count ?? 0),
            'following_count' => (int) ($this->following_count ?? 0),
            'is_following' => (bool) ($this->is_following ?? false),
        ];
    }
}
