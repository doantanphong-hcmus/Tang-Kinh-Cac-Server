<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\PromoCodeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * A percentage off one book purchase; each reader can use a code once. Orders keep their own copy of the discount.
 *
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 */
#[Fillable(['code', 'percent', 'starts_at', 'ends_at', 'is_active', 'new_buyers_only', 'max_uses', 'used_count'])]
class PromoCode extends Model
{
    /** @use HasFactory<PromoCodeFactory> */
    use HasFactory;

    /** Codes are stored in upper case, so compare against upper-cased input. */
    public const string FORMAT = '/\A[A-Z0-9_-]{3,32}\z/';

    /**
     * The books the code is limited to; none means every book.
     *
     * @return BelongsToMany<Book, $this>
     */
    public function books(): BelongsToMany
    {
        return $this->belongsToMany(Book::class, 'promo_code_book');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'percent' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'is_active' => 'boolean',
            'new_buyers_only' => 'boolean',
            'max_uses' => 'integer',
            'used_count' => 'integer',
        ];
    }
}
