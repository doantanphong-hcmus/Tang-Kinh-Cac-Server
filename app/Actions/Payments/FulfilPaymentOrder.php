<?php

declare(strict_types=1);

namespace App\Actions\Payments;

use App\Models\BookOwnership;
use App\Models\PaymentOrder;
use App\Models\User;
use App\Models\VipPeriod;
use App\Models\WalletEntry;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Grants what an order bought: balance for a top-up, the book, or a VIP period. The caller holds the order lock inside a transaction
 * and marks the order paid in that same transaction.
 */
final class FulfilPaymentOrder
{
    /**
     * Returns false when the reader already owns the book through another order or a support grant.
     */
    public function handle(PaymentOrder $order): bool
    {
        if ($order->product_type === 'top_up') {
            // The partial unique index on wallet_entries.order_id stops a second credit for the same order.
            WalletEntry::post(User::query()->lockForUpdate()->findOrFail($order->user_id), 'top_up', $order->amount_vnd, $order);

            return true;
        }

        if ($order->product_type === 'book') {
            try {
                // Savepoint: the live-ownership unique index decides, and the outer transaction stays usable.
                DB::transaction(fn (): BookOwnership => BookOwnership::query()->create([
                    'user_id' => $order->user_id,
                    'book_id' => $order->book_id,
                    'order_id' => $order->id,
                ]));
            } catch (UniqueConstraintViolationException) {
                return false;
            }

            return true;
        }

        // The user lock serialises renewals, so two packages confirmed back to back stack instead of overlapping.
        $user = User::query()->lockForUpdate()->findOrFail($order->user_id);
        $startsAt = Carbon::now()->max($user->vip_expires_at ?? Carbon::now());
        $endsAt = $startsAt->copy()->addDays((int) $order->vip_duration_days);

        VipPeriod::query()->create([
            'user_id' => $user->id,
            'order_id' => $order->id,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ]);
        $user->vip_expires_at = $endsAt;
        $user->save();

        return true;
    }
}
