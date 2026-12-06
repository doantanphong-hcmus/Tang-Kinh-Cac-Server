<?php

declare(strict_types=1);

namespace App\Actions\Payments;

use App\Models\PaymentOrder;
use App\Models\PaymentTransaction;
use Illuminate\Support\Facades\DB;

/**
 * Matches one stored incoming transfer to its order and grants the purchase (plan §6.4).
 * The order status, the entitlement and the transaction outcome commit together or not at all,
 * and a transfer that already has an outcome is never processed again.
 * Locks are always taken transaction → order → user, so concurrent notices cannot deadlock.
 */
final class ProcessIncomingTransfer
{
    public function __construct(private readonly FulfilPaymentOrder $fulfilPaymentOrder) {}

    public function handle(PaymentTransaction $transaction): void
    {
        DB::transaction(function () use ($transaction): void {
            $transaction = PaymentTransaction::query()->lockForUpdate()->findOrFail($transaction->id);

            if ($transaction->transfer_type !== 'in' || $transaction->match_status !== null) {
                return;
            }

            $references = $this->references((string) $transaction->content);

            if (count($references) !== 1) {
                $transaction->update(['match_status' => $references === [] ? 'unmatched' : 'ambiguous_reference']);

                return;
            }

            $order = PaymentOrder::query()->where('reference', $references[0])->lockForUpdate()->first();

            if ($order === null) {
                $transaction->update(['match_status' => 'unmatched']);

                return;
            }

            $outcome = $this->settle($order, $transaction);
            $transaction->update(['matched_order_id' => $order->id, 'match_status' => $outcome]);
        });
    }

    /**
     * @return list<string>
     */
    private function references(string $content): array
    {
        $prefix = preg_quote((string) config('payments.reference_prefix'), '/');
        preg_match_all("/\\b{$prefix}[0-9A-Z]{8}\\b/", mb_strtoupper($content), $matches);

        return array_values(array_unique($matches[0]));
    }

    /**
     * Applies the rule table to a locked order and returns the transaction outcome.
     */
    private function settle(PaymentOrder $order, PaymentTransaction $transaction): string
    {
        // A second transfer for a paid order, or any transfer for an order already in review, leaves the order alone.
        if (in_array($order->status, ['paid', 'under_review'], true)) {
            return 'order_closed';
        }

        $problem = match (true) {
            $order->status === 'cancelled' => 'order_closed',
            $transaction->amount_vnd !== $order->amount_vnd => 'amount_mismatch',
            // Bank time, not arrival time: a transfer made in the window but notified late still honours the quote.
            $transaction->transaction_date->greaterThan($order->expires_at) => 'late',
            default => $this->fulfilPaymentOrder->handle($order) ? null : 'already_owned',
        };

        if ($problem !== null) {
            $order->update(['status' => 'under_review', 'review_reason' => $problem]);

            return $problem;
        }

        $order->update(['status' => 'paid', 'paid_at' => now()]);

        return 'matched';
    }
}
