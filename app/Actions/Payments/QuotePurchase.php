<?php

declare(strict_types=1);

namespace App\Actions\Payments;

use App\BookAccessLevel;
use App\Exceptions\BookNotFound;
use App\Exceptions\PurchaseRejected;
use App\Models\Book;
use App\Models\PaymentOrder;
use App\Models\PromoCode;
use App\Models\User;
use Carbon\CarbonInterface;

/**
 * The server-side price of a book or VIP package for one reader. Orders (PAY09) freeze these terms.
 *
 * @phpstan-type Discount array{type: 'vip_member'|'promo_code', code: string|null, percent: int, amount_vnd: int}
 * @phpstan-type Quote array{
 *     product_type: 'book'|'vip_package',
 *     book: Book|null,
 *     vip_package_code: string|null,
 *     product_name: string,
 *     list_price_vnd: int,
 *     discount_vnd: int,
 *     discount_reason: 'vip_member'|null,
 *     discounts: list<Discount>,
 *     promo_code_id: int|null,
 *     amount_vnd: int,
 *     vip_duration_days: int|null,
 *     vip_starts_at: CarbonInterface|null,
 *     vip_expires_at: CarbonInterface|null,
 *     benefits: string,
 * }
 */
final class QuotePurchase
{
    public const string RENEWAL_NOTE = 'Thời gian mới được cộng nối tiếp sau hạn VIP hiện tại.';

    /**
     * @param  string|null  $promoCode  in upper case
     * @return Quote
     */
    public function forBook(User $user, int $bookId, ?string $promoCode = null): array
    {
        $book = Book::query()->visibleToReaders()->find($bookId) ?? throw new BookNotFound;

        if ($book->access_level === BookAccessLevel::Free || $book->price_vnd === null) {
            throw PurchaseRejected::bookNotPurchasable();
        }

        if ($user->ownsBook($book)) {
            throw PurchaseRejected::bookAlreadyOwned();
        }

        $vipPercent = (int) config('payments.vip_discount_percent');
        $vipDiscount = $user->hasActiveVip() ? self::percentDiscount($book->price_vnd, $vipPercent) : 0;
        $discounts = $vipDiscount > 0
            ? [['type' => 'vip_member', 'code' => null, 'percent' => $vipPercent, 'amount_vnd' => $vipDiscount]]
            : [];

        $promo = $promoCode === null ? null : $this->usablePromoCode($user, $promoCode, $book);
        if ($promo !== null) {
            $discounts[] = [
                'type' => 'promo_code',
                'code' => $promo->code,
                'percent' => $promo->percent,
                'amount_vnd' => self::percentDiscount($book->price_vnd - $vipDiscount, $promo->percent),
            ];
        }

        $discount = array_sum(array_column($discounts, 'amount_vnd'));

        return [
            'product_type' => 'book',
            'book' => $book,
            'vip_package_code' => null,
            'product_name' => $book->title,
            'list_price_vnd' => $book->price_vnd,
            'discount_vnd' => $discount,
            // Older app versions read this field and know only the VIP reason.
            'discount_reason' => $vipDiscount > 0 ? 'vip_member' : null,
            'discounts' => $discounts,
            'promo_code_id' => $promo?->id,
            'amount_vnd' => $book->price_vnd - $discount,
            'vip_duration_days' => null,
            'vip_starts_at' => null,
            'vip_expires_at' => null,
            'benefits' => 'Đọc ebook và nghe sách nói vĩnh viễn, kể cả khi VIP hết hạn.',
        ];
    }

    /**
     * @param  string|null  $promoCode  in upper case; always refused, because codes are for books only
     * @return Quote
     */
    public function forVipPackage(User $user, string $packageCode, ?string $promoCode = null): array
    {
        $package = config("payments.vip_packages.{$packageCode}");

        if (! is_array($package)) {
            throw PurchaseRejected::vipPackageNotFound();
        }

        if ($promoCode !== null) {
            $this->usablePromoCode($user, $promoCode, null);
        }

        // Renewal stacks on the current expiry; the real dates are set when payment is confirmed.
        $startsAt = $user->hasActiveVip() ? $user->vip_expires_at : now();

        return [
            'product_type' => 'vip_package',
            'book' => null,
            'vip_package_code' => $packageCode,
            'product_name' => $package['name'],
            'list_price_vnd' => $package['price_vnd'],
            'discount_vnd' => 0,
            'discount_reason' => null,
            'discounts' => [],
            'promo_code_id' => null,
            'amount_vnd' => $package['price_vnd'],
            'vip_duration_days' => $package['duration_days'],
            'vip_starts_at' => $startsAt,
            'vip_expires_at' => $startsAt?->copy()->addDays($package['duration_days']),
            'benefits' => "Mở toàn bộ thư viện VIP trong {$package['duration_days']} ngày.",
        ];
    }

    /**
     * @return list<Quote>
     */
    public function allVipPackages(User $user): array
    {
        return array_map(
            fn (string $code): array => $this->forVipPackage($user, $code),
            array_keys((array) config('payments.vip_packages')),
        );
    }

    /**
     * Plan D3: floor the discount to whole VND, so the reader never pays a fraction.
     */
    public static function percentDiscount(int $priceVnd, int $percent): int
    {
        return intdiv($priceVnd * $percent, 100);
    }

    /**
     * The order of these checks decides which error the reader sees when several apply.
     *
     * @param  Book|null  $book  null for a VIP package
     */
    private function usablePromoCode(User $user, string $code, ?Book $book): PromoCode
    {
        // The format check also keeps bytes PostgreSQL rejects out of the query.
        $promo = preg_match(PromoCode::FORMAT, $code) === 1
            ? PromoCode::query()->where('code', $code)->first()
            : null;

        if ($promo === null || ! $promo->is_active || $promo->starts_at->isFuture()) {
            throw PurchaseRejected::promoCodeInvalid();
        }

        if (! $promo->ends_at->isFuture()) {
            throw PurchaseRejected::promoCodeExpired();
        }

        $bookIds = $promo->books()->pluck('books.id');
        if ($book === null || ($bookIds->isNotEmpty() && ! $bookIds->contains($book->id))) {
            throw PurchaseRejected::promoCodeNotApplicable();
        }

        $orders = PaymentOrder::query()->whereBelongsTo($user);
        if ((clone $orders)->where('promo_code_id', $promo->id)->exists()) {
            throw PurchaseRejected::promoCodeAlreadyUsed();
        }

        // A refunded purchase stays paid, so it still counts: refunding must not make someone a new buyer again.
        if ($promo->new_buyers_only && $orders->where('product_type', 'book')->where('status', 'paid')->exists()) {
            throw PurchaseRejected::promoCodeNotEligible();
        }

        if ($promo->max_uses !== null && $promo->used_count >= $promo->max_uses) {
            throw PurchaseRejected::promoCodeUsedUp();
        }

        return $promo;
    }
}
