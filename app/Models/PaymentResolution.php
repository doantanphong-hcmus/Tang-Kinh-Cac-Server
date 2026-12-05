<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An append-only support decision about a transaction and/or an order.
 */
#[Fillable(['transaction_id', 'order_id', 'action', 'note', 'recorded_by'])]
class PaymentResolution extends Model
{
    public const UPDATED_AT = null;

    /** @return BelongsTo<PaymentTransaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(PaymentTransaction::class, 'transaction_id');
    }

    /** @return BelongsTo<PaymentOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(PaymentOrder::class, 'order_id');
    }
}
