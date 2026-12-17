<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\PaymentOrderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * One purchase attempt with its terms frozen at creation: a top-up paid by bank transfer, or a book or VIP package paid from the balance.
 *
 * @property 'top_up'|'book'|'vip_package' $product_type
 * @property Carbon $expires_at
 * @property Carbon|null $paid_at
 * @property Carbon|null $cancelled_at
 */
#[Fillable([
    'user_id',
    'reference',
    'product_type',
    'book_id',
    'vip_package_code',
    'product_name',
    'list_price_vnd',
    'discount_vnd',
    'discount_reason',
    'amount_vnd',
    'vip_duration_days',
    'status',
    'review_reason',
    'refund_status',
    'expires_at',
    'paid_at',
    'cancelled_at',
    'purchase_request_id',
])]
class PaymentOrder extends Model
{
    /** @use HasFactory<PaymentOrderFactory> */
    use HasFactory;

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Book, $this> */
    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }

    /** @return HasMany<PaymentTransaction, $this> */
    public function transactions(): HasMany
    {
        return $this->hasMany(PaymentTransaction::class, 'matched_order_id');
    }

    /** @return HasOne<BookOwnership, $this> */
    public function ownership(): HasOne
    {
        return $this->hasOne(BookOwnership::class, 'order_id');
    }

    /** @return HasOne<VipPeriod, $this> */
    public function vipPeriod(): HasOne
    {
        return $this->hasOne(VipPeriod::class, 'order_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'list_price_vnd' => 'integer',
            'discount_vnd' => 'integer',
            'amount_vnd' => 'integer',
            'vip_duration_days' => 'integer',
            'expires_at' => 'datetime',
            'paid_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }
}
