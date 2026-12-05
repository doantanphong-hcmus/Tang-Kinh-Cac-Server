<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE books DROP CONSTRAINT books_access_level_check');
        DB::statement("ALTER TABLE books ADD CONSTRAINT books_access_level_check CHECK (access_level IN ('free', 'vip', 'premium'))");

        Schema::table('books', function (Blueprint $table): void {
            $table->unsignedInteger('price_vnd')->nullable();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE books ADD CONSTRAINT books_price_check
            CHECK ((price_vnd IS NULL OR price_vnd > 0) AND (access_level <> 'free' OR price_vnd IS NULL))
            SQL);

        Schema::table('users', function (Blueprint $table): void {
            $table->timestampTz('vip_expires_at')->nullable();
        });

        // Plan D7: legacy VIP flags have no expiry, so they become non-VIP and are listed for manual handling.
        $legacyVipUserIds = DB::table('users')->where('membership', 'vip')->pluck('id')->all();
        if ($legacyVipUserIds !== []) {
            Log::warning('Legacy VIP users lost VIP when membership became vip_expires_at; grant them a period manually.', [
                'user_ids' => $legacyVipUserIds,
            ]);
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('membership');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->enum('membership', ['standard', 'vip'])->default('standard');
        });

        DB::table('users')->where('vip_expires_at', '>', now())->update(['membership' => 'vip']);

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('vip_expires_at');
        });

        DB::statement('ALTER TABLE books DROP CONSTRAINT books_price_check');

        Schema::table('books', function (Blueprint $table): void {
            $table->dropColumn('price_vnd');
        });

        // Fails while premium books exist, so a rollback never silently changes a book's tier.
        DB::statement('ALTER TABLE books DROP CONSTRAINT books_access_level_check');
        DB::statement("ALTER TABLE books ADD CONSTRAINT books_access_level_check CHECK (access_level IN ('free', 'vip'))");
    }
};
