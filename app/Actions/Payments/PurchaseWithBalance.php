<?php

declare(strict_types=1);

namespace App\Actions\Payments;

use App\Exceptions\PurchaseRejected;
use App\Models\PaymentOrder;
use App\Models\PromoCode;
use App\Models\User;
use App\Models\WalletEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Buys a book or VIP package from the reader's balance: the order, the access and the debit commit together or not at all.
 * The caller reads wasRecentlyCreated to tell a new purchase from a replayed request.
 */
final class PurchaseWithBalance
{
    public function __construct(
        private readonly QuotePurchase $quotePurchase,
        private readonly FulfilPaymentOrder $fulfilPaymentOrder,
    ) {}

    /**
     * @param  'book'|'vip_package'  $productType
     * @param  string|null  $promoCode  in upper case
     */
    public function handle(User $user, string $productType, int|string $product, string $requestId, ?string $promoCode = null): PaymentOrder
    {
        return DB::transaction(function () use ($user, $productType, $product, $requestId, $promoCode): PaymentOrder {
            // The user lock serialises the reader's purchases, top-up credits and refunds, so the balance check cannot race.
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->id);

            $previous = PaymentOrder::query()
                ->where('user_id', $lockedUser->id)
                ->where('purchase_request_id', $requestId)
                ->first();

            if ($previous !== null) {
                $samePurchase = $previous->promoCode?->code === $promoCode && $previous->product_type === $productType && ($productType === 'book'
                    ? $previous->book_id === (int) $product
                    : $previous->vip_package_code === (string) $product);

                return $samePurchase ? $previous : throw PurchaseRejected::purchaseRequestReused();
            }

            $quote = $productType === 'book'
                ? $this->quotePurchase->forBook($lockedUser, (int) $product, $promoCode)
                : $this->quotePurchase->forVipPackage($lockedUser, (string) $product, $promoCode);

            if ($lockedUser->balance_vnd < $quote['amount_vnd']) {
                throw PurchaseRejected::insufficientBalance();
            }

            // One conditional update claims the use, so two readers after the last one cannot both get it.
            if ($quote['promo_code_id'] !== null && PromoCode::query()->whereKey($quote['promo_code_id'])
                ->where(fn (Builder $query): Builder => $query->whereNull('max_uses')->orWhereColumn('used_count', '<', 'max_uses'))
                ->increment('used_count') === 0) {
                throw PurchaseRejected::promoCodeUsedUp();
            }

            $order = CreatePaymentOrder::insertWithFreshReference([
                'user_id' => $lockedUser->id,
                'product_type' => $quote['product_type'],
                'book_id' => $quote['book']?->id,
                'vip_package_code' => $quote['vip_package_code'],
                'product_name' => $quote['product_name'],
                'list_price_vnd' => $quote['list_price_vnd'],
                'discount_vnd' => $quote['discount_vnd'],
                'discount_reason' => $quote['discount_reason'],
                'discounts' => $quote['discounts'],
                'promo_code_id' => $quote['promo_code_id'],
                'amount_vnd' => $quote['amount_vnd'],
                'vip_duration_days' => $quote['vip_duration_days'],
                'status' => 'paid',
                'review_reason' => null,
                'refund_status' => 'none',
                'expires_at' => now(),
                'paid_at' => now(),
                'cancelled_at' => null,
                'purchase_request_id' => $requestId,
            ]);

            // False means another order won the ownership race; throwing rolls the whole purchase back, debit included.
            if (! $this->fulfilPaymentOrder->handle($order)) {
                throw PurchaseRejected::bookAlreadyOwned();
            }

            WalletEntry::post($lockedUser, 'purchase', -$order->amount_vnd, $order);

            return $order;
        });
    }
}
