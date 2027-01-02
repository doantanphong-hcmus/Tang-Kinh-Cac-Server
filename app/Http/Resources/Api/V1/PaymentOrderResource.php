<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Actions\Payments\BuildVietQrPayload;
use App\Models\PaymentOrder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PaymentOrder */
final class PaymentOrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $book = $this->book;

        return [
            'reference' => $this->reference,
            'status' => $this->status,
            'review_reason' => $this->review_reason,
            'refund_status' => $this->refund_status,
            'product' => [
                'type' => $this->product_type,
                'book' => $book === null ? null : [
                    'id' => $book->id,
                    'slug' => $book->slug,
                    'title' => $book->title,
                    'access_level' => $book->access_level->value,
                ],
                'vip_package' => $this->vip_package_code === null ? null : [
                    'code' => $this->vip_package_code,
                    'name' => $this->product_name,
                ],
            ],
            'list_price_vnd' => $this->list_price_vnd,
            'discount_vnd' => $this->discount_vnd,
            'discounts' => $this->discounts,
            'amount_vnd' => $this->amount_vnd,
            'vip_duration_days' => $this->vip_duration_days,
            'created_at' => $this->created_at?->utc()->format('Y-m-d\TH:i:s\Z'),
            'expires_at' => $this->expires_at->utc()->format('Y-m-d\TH:i:s\Z'),
            'paid_at' => $this->paid_at?->utc()->format('Y-m-d\TH:i:s\Z'),
            'fulfilment' => match (true) {
                $this->product_type === 'top_up' && $this->status === 'paid' => [
                    'type' => 'wallet_credit',
                    'book_id' => null,
                    'acquired_at' => $this->paid_at?->utc()->format('Y-m-d\TH:i:s\Z'),
                    'starts_at' => null,
                    'ends_at' => null,
                    'revoked_at' => null,
                ],
                $this->ownership !== null => [
                    'type' => 'book_ownership',
                    'book_id' => $this->ownership->book_id,
                    'acquired_at' => $this->ownership->created_at?->utc()->format('Y-m-d\TH:i:s\Z'),
                    'starts_at' => null,
                    'ends_at' => null,
                    'revoked_at' => $this->ownership->revoked_at?->utc()->format('Y-m-d\TH:i:s\Z'),
                ],
                $this->vipPeriod !== null => [
                    'type' => 'vip_period',
                    'book_id' => null,
                    'acquired_at' => $this->vipPeriod->created_at?->utc()->format('Y-m-d\TH:i:s\Z'),
                    'starts_at' => $this->vipPeriod->starts_at->utc()->format('Y-m-d\TH:i:s\Z'),
                    'ends_at' => $this->vipPeriod->ends_at->utc()->format('Y-m-d\TH:i:s\Z'),
                    'revoked_at' => $this->vipPeriod->revoked_at?->utc()->format('Y-m-d\TH:i:s\Z'),
                ],
                default => null,
            },
            // Only a live unpaid order shows where to pay; anything else would invite a late or duplicate transfer.
            'instructions' => $this->status === 'pending' && $this->expires_at->isFuture() ? [
                'bank_name' => config('payments.bank.name'),
                'bank_bin' => config('payments.bank.bin'),
                'account_number' => config('payments.bank.account_number'),
                'account_name' => config('payments.bank.account_name'),
                'amount_vnd' => $this->amount_vnd,
                'transfer_content' => $this->reference,
                'qr_payload' => BuildVietQrPayload::build(
                    (string) config('payments.bank.bin'),
                    (string) config('payments.bank.account_number'),
                    $this->amount_vnd,
                    $this->reference,
                ),
                'expires_at' => $this->expires_at->utc()->format('Y-m-d\TH:i:s\Z'),
            ] : null,
            'support' => [
                'contact' => config('payments.support_contact'),
                // Requirement §5: a reader whose transfer is not confirmed yet must not pay twice.
                'message' => in_array($this->status, ['pending', 'under_review'], true)
                    ? "Nếu bạn đã chuyển khoản nhưng đơn chưa cập nhật, đừng chuyển lại. Hãy liên hệ hỗ trợ kèm mã {$this->reference}."
                    : null,
            ],
        ];
    }
}
