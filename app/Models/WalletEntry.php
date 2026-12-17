<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\WalletEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One change to a reader's balance: + for a top-up or refund, − for a purchase. Rows are never updated or deleted.
 *
 * @property 'top_up'|'purchase'|'refund' $type
 * @property int $amount_vnd
 * @property int $balance_after_vnd
 * @property Carbon $created_at
 */
#[Fillable(['user_id', 'type', 'amount_vnd', 'balance_after_vnd', 'order_id', 'refund_id'])]
class WalletEntry extends Model
{
    /** @use HasFactory<WalletEntryFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    /**
     * Moves the reader's balance and writes the matching ledger row. The caller holds the user row lock
     * inside a transaction, so the column and the ledger can never drift apart.
     *
     * @param  'top_up'|'purchase'|'refund'  $type
     */
    public static function post(User $lockedUser, string $type, int $amountVnd, PaymentOrder $order, ?PaymentRefund $refund = null): self
    {
        $lockedUser->balance_vnd += $amountVnd;
        $lockedUser->save();

        return self::query()->create([
            'user_id' => $lockedUser->id,
            'type' => $type,
            'amount_vnd' => $amountVnd,
            'balance_after_vnd' => $lockedUser->balance_vnd,
            'order_id' => $order->id,
            'refund_id' => $refund?->id,
        ]);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<PaymentOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(PaymentOrder::class, 'order_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'amount_vnd' => 'integer',
            'balance_after_vnd' => 'integer',
            'created_at' => 'datetime',
        ];
    }
}
