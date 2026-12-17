<?php

declare(strict_types=1);

namespace App\Actions\Payments;

use App\Exceptions\PurchaseRejected;
use App\Models\PaymentOrder;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Opens a pending top-up the reader pays by bank transfer, or returns their identical live pending top-up.
 * The caller reads wasRecentlyCreated to tell a new order from a reused one.
 */
final class CreatePaymentOrder
{
    private const string CROCKFORD_BASE32 = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    private const int REFERENCE_ATTEMPTS = 3;

    /**
     * The amount must be one of config('payments.top_up_amounts'); TopUpRequest checks it.
     */
    public function handle(User $user, int $amountVnd): PaymentOrder
    {
        if (! config('payments.checkout_enabled')) {
            throw PurchaseRejected::checkoutDisabled();
        }

        return DB::transaction(function () use ($user, $amountVnd): PaymentOrder {
            // Locking the reader row serialises their checkouts, so the reuse check and the pending cap cannot race.
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->id);

            $livePending = PaymentOrder::query()
                ->where('user_id', $lockedUser->id)
                ->where('status', 'pending')
                ->where('expires_at', '>', now());

            $identical = (clone $livePending)
                ->where('product_type', 'top_up')
                ->where('amount_vnd', $amountVnd)
                ->latest('id')
                ->first();

            if ($identical !== null) {
                return $identical;
            }

            if ($livePending->count() >= (int) config('payments.max_pending_orders')) {
                throw PurchaseRejected::tooManyPendingOrders();
            }

            return self::insertWithFreshReference([
                'user_id' => $lockedUser->id,
                'product_type' => 'top_up',
                'book_id' => null,
                'vip_package_code' => null,
                'product_name' => 'Nạp '.number_format($amountVnd, 0, ',', '.').' ₫',
                'list_price_vnd' => $amountVnd,
                'discount_vnd' => 0,
                'discount_reason' => null,
                'amount_vnd' => $amountVnd,
                'vip_duration_days' => null,
                'status' => 'pending',
                'review_reason' => null,
                'refund_status' => 'none',
                'expires_at' => now()->addMinutes((int) config('payments.window_minutes')),
                'paid_at' => null,
                'cancelled_at' => null,
            ]);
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
     * Inserts an order under a fresh reference, retrying on the rare collision. Call inside a transaction.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function insertWithFreshReference(array $attributes): PaymentOrder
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
