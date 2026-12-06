<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Payments\ProcessIncomingTransfer;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\SepayWebhookRequest;
use App\Models\PaymentTransaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

final class SepayWebhookController extends Controller
{
    /**
     * Stores every notice as evidence before anything else; a replayed id is ignored by the unique key.
     * Matching runs in its own transaction, so a failure there keeps the evidence, returns 500,
     * and SePay's retry processes the stored row again (it is skipped once it has an outcome).
     */
    public function __invoke(SepayWebhookRequest $request, ProcessIncomingTransfer $processIncomingTransfer): JsonResponse
    {
        $providerTransactionId = (string) $request->integer('id');
        $recipient = (string) config('payments.bank.account_number');
        $isIncoming = $request->input('transferType') === 'in';
        $reachedOurAccount = $recipient !== ''
            && in_array($recipient, [$request->input('accountNumber'), $request->input('subAccount')], true);

        PaymentTransaction::query()->insertOrIgnore([
            'provider' => 'sepay',
            'provider_transaction_id' => $providerTransactionId,
            'gateway' => $request->input('gateway'),
            // SePay reports bank time in Vietnam local time without an offset.
            'transaction_date' => Carbon::createFromFormat('Y-m-d H:i:s', $request->string('transactionDate')->value(), 'Asia/Ho_Chi_Minh')->utc(),
            'account_number' => $request->input('accountNumber'),
            'sub_account' => $request->input('subAccount'),
            'transfer_type' => $request->input('transferType'),
            'amount_vnd' => $request->integer('transferAmount'),
            'content' => $request->input('content'),
            'bank_reference' => $request->input('referenceCode'),
            'raw_payload' => json_encode($request->json()->all(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            // Outgoing transfers are kept as evidence only and never matched (null).
            'match_status' => $isIncoming && ! $reachedOurAccount ? 'recipient_mismatch' : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $processIncomingTransfer->handle(PaymentTransaction::query()
            ->where('provider', 'sepay')
            ->where('provider_transaction_id', $providerTransactionId)
            ->firstOrFail());

        return response()->json(['success' => true]);
    }
}
