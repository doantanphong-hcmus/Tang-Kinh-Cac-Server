<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\PaymentTransactionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An incoming or outgoing bank transfer stored as evidence; rows are never deleted.
 *
 * @property Carbon $transaction_date
 * @property array<string, mixed> $raw_payload
 */
#[Fillable([
    'provider',
    'provider_transaction_id',
    'gateway',
    'transaction_date',
    'account_number',
    'sub_account',
    'transfer_type',
    'amount_vnd',
    'content',
    'bank_reference',
    'raw_payload',
    'matched_order_id',
    'match_status',
])]
class PaymentTransaction extends Model
{
    /** @use HasFactory<PaymentTransactionFactory> */
    use HasFactory;

    /** @return BelongsTo<PaymentOrder, $this> */
    public function matchedOrder(): BelongsTo
    {
        return $this->belongsTo(PaymentOrder::class, 'matched_order_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'transaction_date' => 'datetime',
            'amount_vnd' => 'integer',
            'raw_payload' => 'array',
        ];
    }
}
