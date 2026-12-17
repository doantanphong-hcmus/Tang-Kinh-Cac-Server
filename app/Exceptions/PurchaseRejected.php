<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

final class PurchaseRejected extends RuntimeException implements ShouldntReport
{
    private function __construct(
        public readonly string $apiCode,
        public readonly int $status,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function bookNotPurchasable(): self
    {
        return new self('BOOK_NOT_PURCHASABLE', 422, 'This book is not for sale.');
    }

    public static function bookAlreadyOwned(): self
    {
        return new self('BOOK_ALREADY_OWNED', 409, 'You already own this book.');
    }

    public static function vipPackageNotFound(): self
    {
        return new self('VIP_PACKAGE_NOT_FOUND', 404, 'The VIP package was not found.');
    }

    public static function checkoutDisabled(): self
    {
        return new self('CHECKOUT_DISABLED', 503, 'Purchasing is temporarily unavailable.');
    }

    public static function orderNotCancellable(): self
    {
        return new self('ORDER_NOT_CANCELLABLE', 409, 'Only unpaid orders can be cancelled.');
    }

    public static function tooManyPendingOrders(): self
    {
        return new self('TOO_MANY_PENDING_ORDERS', 429, 'You have too many unpaid orders. Pay or cancel one first.');
    }

    public static function insufficientBalance(): self
    {
        return new self('INSUFFICIENT_BALANCE', 402, 'Your balance is too low. Top up first.');
    }

    public static function purchaseRequestReused(): self
    {
        return new self('PURCHASE_REQUEST_REUSED', 409, 'This request_id was already used for a different product.');
    }
}
