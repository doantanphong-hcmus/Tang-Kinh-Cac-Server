<?php

declare(strict_types=1);

namespace App\Actions\Payments;

use App\BookAccessLevel;
use App\Exceptions\BookNotFound;
use App\Exceptions\PurchaseRejected;
use App\Models\Book;
use App\Models\User;
use Carbon\CarbonInterface;

/**
 * The server-side price of a book or VIP package for one reader. Orders (PAY09) freeze these terms.
 *
 * @phpstan-type Quote array{
 *     product_type: 'book'|'vip_package',
 *     book: Book|null,
 *     vip_package_code: string|null,
 *     product_name: string,
 *     list_price_vnd: int,
 *     discount_vnd: int,
 *     discount_reason: 'vip_member'|null,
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
     * @return Quote
     */
    public function forBook(User $user, int $bookId): array
    {
        $book = Book::query()->visibleToReaders()->find($bookId) ?? throw new BookNotFound;

        if ($book->access_level === BookAccessLevel::Free || $book->price_vnd === null) {
            throw PurchaseRejected::bookNotPurchasable();
        }

        if ($user->ownsBook($book)) {
            throw PurchaseRejected::bookAlreadyOwned();
        }

        $discount = $user->hasActiveVip()
            ? self::vipDiscount($book->price_vnd, (int) config('payments.vip_discount_percent'))
            : 0;

        return [
            'product_type' => 'book',
            'book' => $book,
            'vip_package_code' => null,
            'product_name' => $book->title,
            'list_price_vnd' => $book->price_vnd,
            'discount_vnd' => $discount,
            'discount_reason' => $discount > 0 ? 'vip_member' : null,
            'amount_vnd' => $book->price_vnd - $discount,
            'vip_duration_days' => null,
            'vip_starts_at' => null,
            'vip_expires_at' => null,
            'benefits' => 'Đọc ebook và nghe sách nói vĩnh viễn, kể cả khi VIP hết hạn.',
        ];
    }

    /**
     * @return Quote
     */
    public function forVipPackage(User $user, string $packageCode): array
    {
        $package = config("payments.vip_packages.{$packageCode}");

        if (! is_array($package)) {
            throw PurchaseRejected::vipPackageNotFound();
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
    public static function vipDiscount(int $listPriceVnd, int $percent): int
    {
        return intdiv($listPriceVnd * $percent, 100);
    }
}
