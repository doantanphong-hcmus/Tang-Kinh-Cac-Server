<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Payments\QuotePurchase;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\QuotePaymentRequest;
use App\Http\Resources\Api\V1\PaymentQuoteResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PaymentQuoteController extends Controller
{
    public function show(QuotePaymentRequest $request, QuotePurchase $quotePurchase): PaymentQuoteResource
    {
        $promoCode = $request->filled('promo_code') ? $request->string('promo_code')->upper()->value() : null;

        return new PaymentQuoteResource($request->input('product_type') === 'book'
            ? $quotePurchase->forBook($request->user(), $request->integer('book_id'), $promoCode)
            : $quotePurchase->forVipPackage($request->user(), $request->string('package_code')->value(), $promoCode));
    }

    public function vipPackages(Request $request, QuotePurchase $quotePurchase): JsonResponse
    {
        return response()->json([
            'data' => array_map(fn (array $quote): array => [
                'code' => $quote['vip_package_code'],
                'name' => $quote['product_name'],
                'price_vnd' => $quote['amount_vnd'],
                'duration_days' => $quote['vip_duration_days'],
                'projected_starts_at' => $quote['vip_starts_at']?->utc()->format('Y-m-d\TH:i:s\Z'),
                'projected_expires_at' => $quote['vip_expires_at']?->utc()->format('Y-m-d\TH:i:s\Z'),
                'renewal_note' => QuotePurchase::RENEWAL_NOTE,
            ], $quotePurchase->allVipPackages($request->user())),
        ], headers: ['Content-Type' => 'application/json; charset=utf-8']);
    }
}
