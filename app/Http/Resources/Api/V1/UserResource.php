<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin User */
final class UserResource extends JsonResource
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
            'full_name' => $this->full_name,
            'username' => $this->username,
            'birth_date' => $this->birth_date?->toDateString(),
            'phone_number' => $this->phone_number,
            'email' => $this->email,
            'role' => $this->role->value,
            'membership' => $this->hasActiveVip() ? 'vip' : 'standard',
            'avatar_url' => $this->profileImageUrl('avatar'),
            'cover_url' => $this->profileImageUrl('cover'),
        ];
    }
}
