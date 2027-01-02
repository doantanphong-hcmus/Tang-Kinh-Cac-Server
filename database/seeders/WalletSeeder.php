<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Actions\Payments\CreatePaymentOrder;
use App\Actions\Payments\FulfilPaymentOrder;
use App\Models\User;
use App\Models\WalletEntry;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Gives vipmember and normalmember one paid 500.000 ₫ top-up each, so the app shows a balance on localhost, where SePay cannot reach.
 * The credit goes through FulfilPaymentOrder, the same path a real bank transfer takes; reseeding never adds a second one.
 */
final class WalletSeeder extends Seeder
{
    public function __construct(private readonly FulfilPaymentOrder $fulfilPaymentOrder) {}

    public function run(): void
    {
        $passwordHash = config('seeding.demo_password_hash');
        if (! app()->environment('local', 'testing') || ! is_string($passwordHash) || $passwordHash === '') {
            return;
        }

        $readers = User::query()->whereIn('username', ['vipmember', 'normalmember'])
            ->whereNotIn('id', WalletEntry::query()->select('user_id'))->get();

        foreach ($readers as $reader) {
            $this->topUp($reader);
        }
    }

    private function topUp(User $reader): void
    {
        DB::transaction(function () use ($reader): void {
            $order = CreatePaymentOrder::insertWithFreshReference([
                'user_id' => $reader->id,
                'product_type' => 'top_up',
                'product_name' => 'Nạp 500.000 ₫',
                'list_price_vnd' => 500000,
                'discount_vnd' => 0,
                'amount_vnd' => 500000,
                'status' => 'paid',
                'refund_status' => 'none',
                'expires_at' => now(),
                'paid_at' => now(),
            ]);
            $this->fulfilPaymentOrder->handle($order);
        });
    }
}
