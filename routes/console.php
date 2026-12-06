<?php

declare(strict_types=1);

use App\Actions\Payments\FulfilPaymentOrder;
use App\Models\BookOwnership;
use App\Models\CommunityPostImage;
use App\Models\PaymentOrder;
use App\Models\PaymentRefund;
use App\Models\PaymentResolution;
use App\Models\PaymentTransaction;
use App\Models\User;
use App\Models\VipPeriod;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('community:prune-images', function (): void {
    $cutoff = now()->subDay();

    CommunityPostImage::query()
        ->whereNull('post_id')
        ->where('created_at', '<', $cutoff)
        ->chunkById(100, function ($images) use ($cutoff): void {
            foreach ($images as $image) {
                DB::transaction(function () use ($image, $cutoff): void {
                    $stale = CommunityPostImage::query()
                        ->whereKey($image->id)
                        ->whereNull('post_id')
                        ->where('created_at', '<', $cutoff)
                        ->lockForUpdate()
                        ->first();

                    if ($stale !== null) {
                        Storage::disk('community')->delete($stale->storage_path);
                        $stale->delete();
                    }
                });
            }
        });

    foreach (Storage::disk('community')->files('images') as $path) {
        if (Storage::disk('community')->lastModified($path) < $cutoff->timestamp
            && ! CommunityPostImage::query()->where('storage_disk', 'community')->where('storage_path', $path)->exists()) {
            Storage::disk('community')->delete($path);
        }
    }
})->purpose('Remove unattached community uploads older than one day');

Schedule::command('community:prune-images')->daily();

// Display only: matching compares bank time with expires_at, so a missed run never changes an outcome.
Artisan::command('payments:expire-orders', function (): void {
    $expired = PaymentOrder::query()
        ->where('status', 'pending')
        ->where('expires_at', '<=', now())
        ->update(['status' => 'expired', 'updated_at' => now()]);

    $this->info("Expired {$expired} unpaid orders.");
})->purpose('Mark unpaid orders past their payment window as expired');

Schedule::command('payments:expire-orders')->everyMinute();

/*
 * Support commands (PAY17). They only append or update rows; financial history is never deleted.
 * shortcut: recorded_by is the OS account running the command, use a --by option or real staff accounts once several people share one server login.
 */
$supportAgent = fn (): string => (string) (getenv('USER') ?: getenv('USERNAME') ?: 'cli');

Artisan::command('payments:review', function (): void {
    $this->table(['Transaction', 'Bank id', 'Amount', 'Status', 'Order', 'Bank time', 'Content'], PaymentTransaction::query()
        ->whereNotIn('match_status', ['matched', 'resolved'])
        ->with('matchedOrder')
        ->oldest('id')
        ->get()
        ->map(fn (PaymentTransaction $transaction): array => [
            $transaction->id,
            $transaction->provider_transaction_id,
            $transaction->amount_vnd,
            $transaction->match_status,
            $transaction->matchedOrder?->reference,
            $transaction->transaction_date->toDateTimeString(),
            mb_strimwidth((string) $transaction->content, 0, 60, '…'),
        ]));

    $this->table(['Order', 'User', 'Amount', 'Reason', 'Created'], PaymentOrder::query()
        ->where('status', 'under_review')
        ->where('refund_status', 'none')
        ->oldest('id')
        ->get()
        ->map(fn (PaymentOrder $order): array => [$order->reference, $order->user_id, $order->amount_vnd, $order->review_reason, $order->created_at?->toDateTimeString()]));
})->purpose('List transfers and orders that need a support decision');

Artisan::command('payments:resolve {transaction : Transaction id from payments:review} {--order= : Order reference, defaults to the matched order} {--fulfil} {--dismiss} {--note=}', function (FulfilPaymentOrder $fulfilPaymentOrder) use ($supportAgent): void {
    if ($this->option('fulfil') === $this->option('dismiss')) {
        $this->fail('Choose exactly one of --fulfil or --dismiss.');
    }
    if (blank($this->option('note'))) {
        $this->fail('--note is required so the decision can be audited.');
    }

    // Lock order matches matching (PAY13): transaction, then order, then user inside FulfilPaymentOrder.
    $order = DB::transaction(function () use ($fulfilPaymentOrder, $supportAgent): ?PaymentOrder {
        $transaction = PaymentTransaction::query()->lockForUpdate()->find($this->argument('transaction'))
            ?? $this->fail('Transaction not found.');
        if (in_array($transaction->match_status, [null, 'matched', 'resolved'], true)) {
            $this->fail("Transaction {$transaction->id} has nothing to resolve (status: ".($transaction->match_status ?? 'unprocessed').').');
        }

        $orderQuery = PaymentOrder::query()->lockForUpdate();
        $order = $this->option('order') !== null
            ? $orderQuery->where('reference', mb_strtoupper((string) $this->option('order')))->first() ?? $this->fail('Order not found.')
            : ($transaction->matched_order_id === null ? null : $orderQuery->find($transaction->matched_order_id));

        if ($this->option('fulfil')) {
            if ($order === null) {
                $this->fail('No order to fulfil: pass --order=<reference>.');
            }
            if ($order->status === 'paid') {
                $this->fail("Order {$order->reference} is already paid; refund the extra transfer instead.");
            }
            if (! $fulfilPaymentOrder->handle($order)) {
                $this->fail("The reader already owns this book; refund order {$order->reference} instead.");
            }
            $order->update(['status' => 'paid', 'paid_at' => now(), 'review_reason' => null]);
        }

        $transaction->update(['match_status' => 'resolved', 'matched_order_id' => $order->id ?? $transaction->matched_order_id]);
        PaymentResolution::query()->create([
            'transaction_id' => $transaction->id,
            'order_id' => $order?->id,
            'action' => $this->option('fulfil') ? 'fulfil' : 'dismiss',
            'note' => (string) $this->option('note'),
            'recorded_by' => $supportAgent(),
        ]);

        return $order;
    });

    $this->info($this->option('fulfil') ? "Order {$order?->reference} paid and access granted." : "Transaction {$this->argument('transaction')} dismissed.");
})->purpose('Settle a reviewed transfer: grant access (--fulfil) or close it with no access (--dismiss)');

Artisan::command('payments:refund {reference} {--amount= : VND, at most what was received minus earlier refunds} {--revoke-access} {--note=}', function () use ($supportAgent): void {
    $amount = filter_var($this->option('amount'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($amount === false) {
        $this->fail('--amount must be a positive whole number of VND.');
    }
    if (blank($this->option('note'))) {
        $this->fail('--note is required so the refund can be audited.');
    }

    $refund = DB::transaction(function () use ($amount, $supportAgent): PaymentRefund {
        $order = PaymentOrder::query()->where('reference', mb_strtoupper((string) $this->argument('reference')))->lockForUpdate()->first()
            ?? $this->fail('Order not found.');
        $received = (int) $order->transactions()->where('transfer_type', 'in')->sum('amount_vnd');
        $refundable = $received - (int) PaymentRefund::query()->where('order_id', $order->id)->sum('amount_vnd');
        if ($amount > $refundable) {
            $this->fail("Only {$refundable} VND of this order can still be refunded.");
        }

        $refund = PaymentRefund::query()->create([
            'order_id' => $order->id,
            'amount_vnd' => $amount,
            'revoke_access' => (bool) $this->option('revoke-access'),
            'note' => (string) $this->option('note'),
            'recorded_by' => $supportAgent(),
        ]);
        $order->update(['refund_status' => 'pending']);

        if ($this->option('revoke-access')) {
            // Only the entitlement this order paid for; other purchases of the reader stay untouched.
            $revoked = BookOwnership::query()->where('order_id', $order->id)->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'revoked_by_refund_id' => $refund->id, 'updated_at' => now()]);
            $period = VipPeriod::query()->where('order_id', $order->id)->whereNull('revoked_at')->first();
            if ($period !== null) {
                $user = User::query()->lockForUpdate()->findOrFail($order->user_id);
                // Periods stack end to end, so removing this one's unused time shortens the membership by exactly that much.
                $unusedSeconds = (int) max(0, now()->max($period->starts_at)->diffInSeconds($period->ends_at, false));
                if ($unusedSeconds > 0 && $user->vip_expires_at !== null) {
                    $user->vip_expires_at = $user->vip_expires_at->copy()->subSeconds($unusedSeconds);
                    $user->save();
                }
                $period->update(['revoked_at' => now()]);
                $revoked++;
            }
            if ($revoked === 0) {
                $this->warn('This order had no live access to revoke.');
            }
        }

        return $refund;
    });

    $this->info("Refund {$refund->id} recorded as pending. Send the money, then run payments:refund-complete {$refund->id} --bank-ref=...");
})->purpose('Record a manual refund for an order, optionally revoking what it bought');

Artisan::command('payments:refund-complete {refund} {--bank-ref= : Reference of the outgoing bank transfer}', function (): void {
    if (blank($this->option('bank-ref'))) {
        $this->fail('--bank-ref is required as proof the money was sent.');
    }

    DB::transaction(function (): void {
        $orderId = PaymentRefund::query()->whereKey($this->argument('refund'))->value('order_id') ?? $this->fail('Refund not found.');
        $order = PaymentOrder::query()->lockForUpdate()->findOrFail($orderId);
        $refund = PaymentRefund::query()->lockForUpdate()->findOrFail($this->argument('refund'));
        if ($refund->status !== 'pending') {
            $this->fail("Refund {$refund->id} is already completed.");
        }

        $refund->update(['status' => 'completed', 'completed_at' => now(), 'bank_reference' => (string) $this->option('bank-ref')]);
        if (! PaymentRefund::query()->where('order_id', $order->id)->where('status', 'pending')->exists()) {
            $order->update(['refund_status' => 'completed']);
        }
    });

    $this->info("Refund {$this->argument('refund')} completed.");
})->purpose('Mark a recorded refund as sent, with the bank transfer reference');
