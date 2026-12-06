<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Models\User;
use App\Models\VipPeriod;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin User */
final class MembershipResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'is_active' => $this->hasActiveVip(),
            'expires_at' => $this->vip_expires_at?->utc()->format('Y-m-d\TH:i:s\Z'),
            'periods' => $this->vipPeriods->map(fn (VipPeriod $period): array => [
                'order_reference' => $period->order->reference,
                'package_code' => $period->order->vip_package_code,
                'starts_at' => $period->starts_at->utc()->format('Y-m-d\TH:i:s\Z'),
                'ends_at' => $period->ends_at->utc()->format('Y-m-d\TH:i:s\Z'),
                'revoked_at' => $period->revoked_at?->utc()->format('Y-m-d\TH:i:s\Z'),
            ])->all(),
        ];
    }
}
