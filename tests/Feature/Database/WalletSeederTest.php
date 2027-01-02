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

    public function test_both_demo_readers_get_one_demo_top_up_however_often_it_runs(): void
    {
        config()->set('seeding.demo_password_hash', Hash::make('12345678'));
        $this->seed(UserSeeder::class);

        $this->seed(WalletSeeder::class);
        $this->seed(WalletSeeder::class);

        foreach (['vip@example.test', 'normal@example.test'] as $email) {
            $reader = User::query()->where('email', $email)->sole();
            $this->assertSame(500000, $reader->balance_vnd);
            $this->assertDatabaseHas('payment_orders', ['user_id' => $reader->id, 'product_type' => 'top_up', 'status' => 'paid', 'amount_vnd' => 500000]);
        }
        $this->assertSame(2, WalletEntry::query()->count());
    }
}
