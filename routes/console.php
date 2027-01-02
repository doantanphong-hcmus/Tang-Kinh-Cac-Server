<?php

declare(strict_types=1);

use App\Actions\Payments\FulfilPaymentOrder;
use App\Models\Article;
use App\Models\ArticleComment;
use App\Models\ArticleImage;
use App\Models\BookOwnership;
use App\Models\CommunityPostImage;
use App\Models\PaymentOrder;
use App\Models\PaymentRefund;
use App\Models\PaymentResolution;
use App\Models\PaymentTransaction;
use App\Models\PromoCode;
use App\Models\User;
use App\Models\VipPeriod;
use App\Models\WalletEntry;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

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

    // Article uploads: same rule, and publishing attaches under the same row lock, so a publish never loses its image.
    ArticleImage::query()
        ->whereNull('article_id')
        ->where('created_at', '<', $cutoff)
        ->chunkById(100, function ($images) use ($cutoff): void {
            foreach ($images as $image) {
                DB::transaction(function () use ($image, $cutoff): void {
                    $stale = ArticleImage::query()->whereKey($image->id)->whereNull('article_id')
                        ->where('created_at', '<', $cutoff)->lockForUpdate()->first();

                    if ($stale !== null) {
                        Storage::disk('community')->delete($stale->storagePath());
                        $stale->delete();
                    }
                });
            }
        });

    foreach (Storage::disk('community')->files('articles') as $path) {
        if (Storage::disk('community')->lastModified($path) < $cutoff->timestamp
            && ! ArticleImage::query()->where('name', basename($path))->exists()) {
            Storage::disk('community')->delete($path);
        }
    }
})->purpose('Remove unattached community and article uploads older than one day');

/*
 * Article moderation (staff run these on the server; there is no admin API).
 */
Artisan::command('articles:feature {article} {--off}', function (): void {
    $updated = Article::query()->whereKey($this->argument('article'))->update(['is_featured' => ! $this->option('off')]);

    $updated === 0 ? $this->fail('Article not found.') : $this->info($this->option('off') ? 'Article unfeatured.' : 'Article featured.');
})->purpose('Feature an article on the home carousel, or remove it with --off');

Artisan::command('articles:reports', function (): void {
    $this->table(['Comment', 'Article', 'Reports', 'Hidden', 'Reasons', 'Body'], ArticleComment::query()
        ->join('article_comment_reports', 'article_comment_reports.comment_id', '=', 'article_comments.id')
        ->groupBy('article_comments.id')
        ->select('article_comments.*')
        ->selectRaw("count(*) as report_count, string_agg(DISTINCT article_comment_reports.reason::text, ', ') as reasons")
        ->orderByDesc('report_count')
        ->get()
        ->map(fn (ArticleComment $comment): array => [
            $comment->id,
            $comment->article_id,
            $comment->getAttribute('report_count'),
            $comment->hidden_at === null ? 'no' : 'yes',
            $comment->getAttribute('reasons'),
            mb_strimwidth($comment->body, 0, 60, '…'),
        ]));
})->purpose('List reported article comments, most reported first');

Artisan::command('articles:hide-comment {comment} {--undo}', function (): void {
    $comment = ArticleComment::query()->find($this->argument('comment')) ?? $this->fail('Comment not found.');
    $comment->update(['hidden_at' => $this->option('undo') ? null : now()]);

    $this->info($this->option('undo') ? 'Comment restored.' : 'Comment hidden.');
})->purpose('Hide an article comment for everyone, or restore it with --undo');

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

Artisan::command('payments:refund {reference} {--amount= : VND, at most what was paid minus earlier refunds} {--revoke-access} {--note=}', function () use ($supportAgent): void {
    $amount = filter_var($this->option('amount'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($amount === false) {
        $this->fail('--amount must be a positive whole number of VND.');
    }
    if (blank($this->option('note'))) {
        $this->fail('--note is required so the refund can be audited.');
    }

    // Money never leaves the app (owner decision 2026-12-17): a refund goes back to the reader's balance at once.
    $refund = DB::transaction(function () use ($amount, $supportAgent): PaymentRefund {
        // Lock order matches matching (PAY13): order, then user.
        $order = PaymentOrder::query()->where('reference', mb_strtoupper((string) $this->argument('reference')))->lockForUpdate()->first()
            ?? $this->fail('Order not found.');
        if ($order->product_type === 'top_up') {
            $this->fail('Top-ups are not refundable.');
        }
        if ($order->status !== 'paid') {
            $this->fail("Only paid orders can be refunded (status: {$order->status}).");
        }
        $refundable = $order->amount_vnd - (int) PaymentRefund::query()->where('order_id', $order->id)->sum('amount_vnd');
        if ($amount > $refundable) {
            $this->fail("Only {$refundable} VND of this order can still be refunded.");
        }

        $refund = PaymentRefund::query()->create([
            'order_id' => $order->id,
            'amount_vnd' => $amount,
            'status' => 'completed',
            'completed_at' => now(),
            'revoke_access' => (bool) $this->option('revoke-access'),
            'note' => (string) $this->option('note'),
            'recorded_by' => $supportAgent(),
        ]);
        $order->update(['refund_status' => 'completed']);

        $user = User::query()->lockForUpdate()->findOrFail($order->user_id);
        WalletEntry::post($user, 'refund', $amount, $order, $refund);

        if ($this->option('revoke-access')) {
            // Only the entitlement this order paid for; other purchases of the reader stay untouched.
            $revoked = BookOwnership::query()->where('order_id', $order->id)->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'revoked_by_refund_id' => $refund->id, 'updated_at' => now()]);
            $period = VipPeriod::query()->where('order_id', $order->id)->whereNull('revoked_at')->first();
            if ($period !== null) {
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

    $this->info("Refund {$refund->id}: {$refund->amount_vnd} VND credited to the reader's balance.");
})->purpose('Refund a paid book or VIP order to the reader\'s balance, optionally revoking what it bought');

Artisan::command('promo:create {code} {--percent= : 1 to 99} {--starts= : Vietnam time, "YYYY-MM-DD HH:MM"} {--ends= : Vietnam time, "YYYY-MM-DD HH:MM"} {--books= : Comma-separated book ids, omit for every book} {--new-buyers : Only readers who never bought a book} {--max-uses= : Omit for unlimited}', function (): void {
    $validator = Validator::make([
        'code' => Str::upper(trim((string) $this->argument('code'))),
        'percent' => $this->option('percent'),
        'starts' => $this->option('starts'),
        'ends' => $this->option('ends'),
        'books' => $this->option('books') === null ? [] : explode(',', (string) $this->option('books')),
        'max-uses' => $this->option('max-uses'),
    ], [
        'code' => ['required', 'regex:'.PromoCode::FORMAT, 'unique:promo_codes,code'],
        'percent' => ['required', 'integer', 'between:1,99'],
        'starts' => ['required', 'date_format:Y-m-d H:i'],
        'ends' => ['required', 'date_format:Y-m-d H:i', 'after:starts'],
        'books.*' => ['required', 'integer', 'distinct', 'exists:books,id'],
        'max-uses' => ['nullable', 'integer', 'min:1'],
    ]);
    if ($validator->fails()) {
        $this->fail(implode(PHP_EOL, $validator->errors()->all()));
    }
    $terms = $validator->validated();

    DB::transaction(function () use ($terms): void {
        PromoCode::query()->create([
            'code' => $terms['code'],
            'percent' => $terms['percent'],
            'starts_at' => Carbon::parse($terms['starts'], 'Asia/Ho_Chi_Minh')->utc(),
            'ends_at' => Carbon::parse($terms['ends'], 'Asia/Ho_Chi_Minh')->utc(),
            'new_buyers_only' => (bool) $this->option('new-buyers'),
            'max_uses' => $terms['max-uses'],
        ])->books()->attach($terms['books'] ?? []);
    });

    $this->info("Promo code {$terms['code']} created.");
})->purpose('Create a promo code for book purchases');

Artisan::command('promo:disable {code} {--undo}', function (): void {
    $promo = PromoCode::query()->where('code', Str::upper(trim((string) $this->argument('code'))))->first()
        ?? $this->fail('Promo code not found.');
    $promo->update(['is_active' => (bool) $this->option('undo')]);

    $this->info("Promo code {$promo->code} ".($promo->is_active ? 'enabled.' : 'disabled.'));
})->purpose('Turn a promo code off, or back on with --undo');
