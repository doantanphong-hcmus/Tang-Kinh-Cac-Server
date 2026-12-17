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
 * Gives vipmember one paid 500.000 ₫ top-up, so the app shows a balance on localhost, where SePay cannot reach.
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

        $reader = User::query()->where('email', 'vip@example.test')->first();
        if ($reader === null || WalletEntry::query()->whereBelongsTo($reader)->exists()) {
            return;
        }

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
