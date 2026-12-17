<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\User;
use App\Models\WalletEntry;
use Database\Seeders\UserSeeder;
use Database\Seeders\WalletSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class WalletSeederTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_vipmember_gets_one_demo_top_up_however_often_it_runs(): void
    {
        config()->set('seeding.demo_password_hash', Hash::make('12345678'));
        $this->seed(UserSeeder::class);

        $this->seed(WalletSeeder::class);
        $this->seed(WalletSeeder::class);

        $vip = User::query()->where('email', 'vip@example.test')->sole();
        $this->assertSame(500000, $vip->balance_vnd);
        $this->assertDatabaseHas('payment_orders', ['user_id' => $vip->id, 'product_type' => 'top_up', 'status' => 'paid', 'amount_vnd' => 500000]);
        $this->assertSame(1, WalletEntry::query()->count());
    }
}
