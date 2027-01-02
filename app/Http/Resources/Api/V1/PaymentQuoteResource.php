<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Actions\Payments\QuotePurchase;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @phpstan-import-type Quote from QuotePurchase
 *
 * @property Quote $resource
 */
final class PaymentQuoteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $quote = $this->resource;
        $book = $quote['book'];

        return [
            'product' => [
                'type' => $quote['product_type'],
                'book' => $book === null ? null : [
                    'id' => $book->id,
                    'slug' => $book->slug,
                    'title' => $book->title,
                    'access_level' => $book->access_level->value,
                ],
                'vip_package' => $quote['vip_package_code'] === null ? null : [
                    'code' => $quote['vip_package_code'],
                    'name' => $quote['product_name'],
                ],
            ],
            'list_price_vnd' => $quote['list_price_vnd'],
            'discount_vnd' => $quote['discount_vnd'],
            'discount_reason' => $quote['discount_reason'],
            'discounts' => $quote['discounts'],
            'amount_vnd' => $quote['amount_vnd'],
            'vip_duration_days' => $quote['vip_duration_days'],
            'vip_starts_at' => $quote['vip_starts_at']?->utc()->format('Y-m-d\TH:i:s\Z'),
            'vip_expires_at' => $quote['vip_expires_at']?->utc()->format('Y-m-d\TH:i:s\Z'),
            'benefits' => $quote['benefits'],
        ];
    }
}
