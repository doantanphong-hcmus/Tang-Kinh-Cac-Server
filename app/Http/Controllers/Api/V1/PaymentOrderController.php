<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Payments\CreatePaymentOrder;
use App\Actions\Payments\PurchaseWithBalance;
use App\Exceptions\PurchaseRejected;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ListCommunityPostsRequest;
use App\Http\Requests\Api\V1\PurchaseRequest;
use App\Http\Requests\Api\V1\TopUpRequest;
use App\Http\Resources\Api\V1\PaymentOrderCollection;
use App\Http\Resources\Api\V1\PaymentOrderResource;
use App\Models\PaymentOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PaymentOrderController extends Controller
{
    public function index(ListCommunityPostsRequest $request): PaymentOrderCollection
    {
        return new PaymentOrderCollection($this->ownOrders($request)
            ->with(['book', 'ownership', 'vipPeriod'])
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($request->integer('per_page', 20)));
    }

    public function topUp(TopUpRequest $request, CreatePaymentOrder $createPaymentOrder): JsonResponse
    {
        return $this->created($createPaymentOrder->handle($request->user(), $request->integer('amount_vnd')));
    }

    public function purchase(PurchaseRequest $request, PurchaseWithBalance $purchaseWithBalance): JsonResponse
    {
        $requestId = $request->string('request_id')->lower()->value();
        $promoCode = $request->filled('promo_code') ? $request->string('promo_code')->upper()->value() : null;

        $order = $request->input('product_type') === 'book'
            ? $purchaseWithBalance->handle($request->user(), 'book', $request->integer('book_id'), $requestId, $promoCode)
            : $purchaseWithBalance->handle($request->user(), 'vip_package', $request->string('package_code')->value(), $requestId, $promoCode);

        return $this->created($order);
    }

    public function show(Request $request, string $reference): PaymentOrderResource
    {
        return new PaymentOrderResource($this->ownOrders($request)->with(['book', 'ownership', 'vipPeriod'])->where('reference', $reference)->firstOrFail());
    }

    public function cancel(Request $request, string $reference): PaymentOrderResource
    {
        // The row lock stops a cancel and an incoming transfer (PAY13) from both changing the same order.
        $order = DB::transaction(function () use ($request, $reference): PaymentOrder {
            $order = $this->ownOrders($request)->where('reference', $reference)->lockForUpdate()->firstOrFail();

            if ($order->status === 'pending') {
                $order->status = 'cancelled';
                $order->cancelled_at = now();
                $order->save();
            } elseif ($order->status !== 'cancelled') {
                throw PurchaseRejected::orderNotCancellable();
            }

            return $order;
        });

        return new PaymentOrderResource($order->load(['book', 'ownership', 'vipPeriod']));
    }

    /**
     * 200 tells the client it got back the order it already started, so it must not pay or show a second purchase.
     */
    private function created(PaymentOrder $order): JsonResponse
    {
        return (new PaymentOrderResource($order))
            ->response()
            ->setStatusCode($order->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Another reader's order is indistinguishable from a missing one (404).
     *
     * @return Builder<PaymentOrder>
     */
    private function ownOrders(Request $request): Builder
    {
        return PaymentOrder::query()->whereBelongsTo($request->user());
    }
}
