<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('promo_codes', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 32)->unique();
            $table->unsignedSmallInteger('percent');
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            $table->boolean('is_active')->default(true);
            $table->boolean('new_buyers_only')->default(false);
            $table->unsignedInteger('max_uses')->nullable();
            $table->unsignedInteger('used_count')->default(0);
            $table->timestampsTz();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE promo_codes ADD CONSTRAINT promo_codes_terms_check
            CHECK (
                code = UPPER(code)
                AND percent BETWEEN 1 AND 99
                AND ends_at > starts_at
                AND used_count >= 0
                AND (max_uses IS NULL OR (max_uses > 0 AND used_count <= max_uses))
            )
            SQL);

        Schema::create('promo_code_book', function (Blueprint $table): void {
            $table->foreignId('promo_code_id')->constrained('promo_codes')->cascadeOnDelete();
            // No rows means every book, so deleting the last listed book must not silently widen the code.
            $table->foreignId('book_id')->constrained('books')->restrictOnDelete();
            $table->primary(['promo_code_id', 'book_id']);
        });

        Schema::table('payment_orders', function (Blueprint $table): void {
            $table->foreignId('promo_code_id')->nullable()->constrained('promo_codes')->restrictOnDelete();
            // json, not jsonb: it is only ever shown, and json keeps the key order the quote API uses.
            $table->json('discounts')->default('[]');
            // One use per reader and code, whatever happens to the order later.
            $table->unique(['user_id', 'promo_code_id']);
        });

        DB::statement("ALTER TABLE payment_orders ADD CONSTRAINT payment_orders_promo_code_check CHECK (promo_code_id IS NULL OR product_type = 'book')");

        // VIP was the only discount before promo codes; its percent was not stored, and CEIL undoes the floored amount.
        DB::statement(<<<'SQL'
            UPDATE payment_orders
            SET discounts = json_build_array(json_build_object(
                'type', 'vip_member',
                'code', NULL,
                'percent', CEIL(discount_vnd * 100.0 / list_price_vnd)::int,
                'amount_vnd', discount_vnd
            ))
            WHERE discount_vnd > 0
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE payment_orders DROP CONSTRAINT payment_orders_promo_code_check');
        Schema::table('payment_orders', function (Blueprint $table): void {
            $table->dropUnique(['user_id', 'promo_code_id']);
            $table->dropConstrainedForeignId('promo_code_id');
            $table->dropColumn('discounts');
        });
        Schema::dropIfExists('promo_code_book');
        Schema::dropIfExists('promo_codes');
    }
};
