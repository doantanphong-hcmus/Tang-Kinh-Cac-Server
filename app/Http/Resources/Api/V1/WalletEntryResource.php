<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Models\WalletEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin WalletEntry */
final class WalletEntryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            // Signed: positive for a top-up or refund, negative for a purchase.
            'amount_vnd' => $this->amount_vnd,
            'balance_after_vnd' => $this->balance_after_vnd,
            'order' => [
                'reference' => $this->order->reference,
                'product_type' => $this->order->product_type,
                'product_name' => $this->order->product_name,
            ],
            'created_at' => $this->created_at->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
    }
}
