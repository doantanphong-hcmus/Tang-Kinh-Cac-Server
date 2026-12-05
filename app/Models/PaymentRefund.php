<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A manual refund recorded by support; money moves outside the system.
 *
 * @property Carbon|null $completed_at
 */
#[Fillable([
    'order_id',
    'transaction_id',
    'amount_vnd',
    'status',
    'revoke_access',
    'note',
    'bank_reference',
    'recorded_by',
    'completed_at',
])]
class PaymentRefund extends Model
{
    /** @return BelongsTo<PaymentOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(PaymentOrder::class, 'order_id');
    }

    /** @return BelongsTo<PaymentTransaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(PaymentTransaction::class, 'transaction_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'amount_vnd' => 'integer',
            'revoke_access' => 'boolean',
            'completed_at' => 'datetime',
        ];
    }
}
