<?php

declare(strict_types=1);

namespace App\Actions\Payments;

use App\Exceptions\PurchaseRejected;
use App\Models\PaymentOrder;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Freezes a server quote into a pending order, or returns the reader's identical live pending order.
 * The caller reads wasRecentlyCreated to tell a new order from a reused one.
 */
final class CreatePaymentOrder
{
    private const string CROCKFORD_BASE32 = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    private const int REFERENCE_ATTEMPTS = 3;

    public function __construct(private readonly QuotePurchase $quotePurchase) {}

    /**
     * @param  'book'|'vip_package'  $productType
     */
    public function handle(User $user, string $productType, int|string $product): PaymentOrder
    {
        if (! config('payments.checkout_enabled')) {
            throw PurchaseRejected::checkoutDisabled();
        }

        return DB::transaction(function () use ($user, $productType, $product): PaymentOrder {
            // Locking the reader row serialises their checkouts, so the reuse check and the pending cap cannot race.
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->id);
            $quote = $productType === 'book'
                ? $this->quotePurchase->forBook($lockedUser, (int) $product)
                : $this->quotePurchase->forVipPackage($lockedUser, (string) $product);

            $livePending = PaymentOrder::query()
                ->where('user_id', $lockedUser->id)
                ->where('status', 'pending')
                ->where('expires_at', '>', now());

            $identical = (clone $livePending)
                ->where('product_type', $quote['product_type'])
                ->where('book_id', $quote['book']?->id)
                ->where('vip_package_code', $quote['vip_package_code'])
                ->latest('id')
                ->first();

            if ($identical !== null) {
                return $identical;
            }

            if ($livePending->count() >= (int) config('payments.max_pending_orders')) {
                throw PurchaseRejected::tooManyPendingOrders();
            }

            $order = $this->insertWithFreshReference([
                'user_id' => $lockedUser->id,
                'product_type' => $quote['product_type'],
                'book_id' => $quote['book']?->id,
                'vip_package_code' => $quote['vip_package_code'],
                'product_name' => $quote['product_name'],
                'list_price_vnd' => $quote['list_price_vnd'],
                'discount_vnd' => $quote['discount_vnd'],
                'discount_reason' => $quote['discount_reason'],
                'amount_vnd' => $quote['amount_vnd'],
                'vip_duration_days' => $quote['vip_duration_days'],
                'status' => 'pending',
                'review_reason' => null,
                'refund_status' => 'none',
                'expires_at' => now()->addMinutes((int) config('payments.window_minutes')),
                'paid_at' => null,
                'cancelled_at' => null,
            ]);

            return $order->setRelation('book', $quote['book']);
        });
    }

    /**
     * Prefix plus 8 random Crockford base32 characters: short enough to type into a bank app, and free of I, L, O and U.
     */
    public static function newReference(): string
    {
        $reference = (string) config('payments.reference_prefix');

        for ($position = 0; $position < 8; $position++) {
            $reference .= self::CROCKFORD_BASE32[random_int(0, 31)];
        }

        return $reference;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function insertWithFreshReference(array $attributes): PaymentOrder
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                // The nested transaction is a savepoint, so PostgreSQL keeps the outer transaction usable after a collision.
                return DB::transaction(fn (): PaymentOrder => PaymentOrder::query()->create(
                    $attributes + ['reference' => self::newReference()],
                ));
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt >= self::REFERENCE_ATTEMPTS) {
                    throw $exception;
                }
            }
        }
    }
}
