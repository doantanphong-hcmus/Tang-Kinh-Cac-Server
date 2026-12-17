<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Wallet (docs/wallet_implementation_plan.md §2): readers top up by bank transfer and buy from the balance.
 * users.balance_vnd is the spendable figure; wallet_entries is the append-only ledger behind it.
 */
return new class extends Migration
{
    private const string TERMS_WITHOUT_TOP_UP = <<<'SQL'
        (
            (product_type = 'book' AND book_id IS NOT NULL AND vip_package_code IS NULL AND vip_duration_days IS NULL)
            OR (product_type = 'vip_package' AND book_id IS NULL AND vip_package_code IS NOT NULL AND vip_duration_days IS NOT NULL AND vip_duration_days > 0)
        )
        SQL;

    private const string TERMS_WITH_TOP_UP = <<<'SQL'
        (
            (product_type = 'book' AND book_id IS NOT NULL AND vip_package_code IS NULL AND vip_duration_days IS NULL)
            OR (product_type = 'vip_package' AND book_id IS NULL AND vip_package_code IS NOT NULL AND vip_duration_days IS NOT NULL AND vip_duration_days > 0)
            OR (product_type = 'top_up' AND book_id IS NULL AND vip_package_code IS NULL AND vip_duration_days IS NULL AND discount_vnd = 0)
        )
        SQL;

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->bigInteger('balance_vnd')->default(0);
        });
        // The last line of defence: no bug can spend money the reader does not have.
        DB::statement('ALTER TABLE users ADD CONSTRAINT users_balance_vnd_check CHECK (balance_vnd >= 0)');

        $this->replaceOrderChecks(['book', 'vip_package', 'top_up'], self::TERMS_WITH_TOP_UP);

        Schema::table('payment_orders', function (Blueprint $table): void {
            // Idempotency key for purchases from the balance: a retried request returns the first order.
            $table->uuid('purchase_request_id')->nullable();
            $table->unique(['user_id', 'purchase_request_id']);
        });

        Schema::create('wallet_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->enum('type', ['top_up', 'purchase', 'refund']);
            $table->bigInteger('amount_vnd');
            $table->bigInteger('balance_after_vnd');
            $table->foreignId('order_id')->constrained('payment_orders')->restrictOnDelete();
            $table->foreignId('refund_id')->nullable()->unique()->constrained('payment_refunds')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['user_id', 'created_at', 'id']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE wallet_entries ADD CONSTRAINT wallet_entries_sign_check
            CHECK (
                balance_after_vnd >= 0
                AND (
                    (type = 'top_up' AND amount_vnd > 0 AND refund_id IS NULL)
                    OR (type = 'purchase' AND amount_vnd < 0 AND refund_id IS NULL)
                    OR (type = 'refund' AND amount_vnd > 0 AND refund_id IS NOT NULL)
                )
            )
            SQL);

        // One credit per top-up and one debit per purchase, however often a webhook or support command runs.
        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX wallet_entries_order_unique
            ON wallet_entries (order_id)
            WHERE type IN ('top_up', 'purchase')
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('payment_orders')->where('product_type', 'top_up')->exists()) {
            throw new RuntimeException('Top-up orders exist; they cannot be represented without the wallet.');
        }

        Schema::dropIfExists('wallet_entries');

        Schema::table('payment_orders', function (Blueprint $table): void {
            $table->dropUnique(['user_id', 'purchase_request_id']);
            $table->dropColumn('purchase_request_id');
        });

        $this->replaceOrderChecks(['book', 'vip_package'], self::TERMS_WITHOUT_TOP_UP);

        DB::statement('ALTER TABLE users DROP CONSTRAINT users_balance_vnd_check');
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('balance_vnd');
        });
    }

    /**
     * Recreates the product type enum and the order terms check, keeping every other rule of the original check.
     *
     * @param  list<string>  $productTypes
     */
    private function replaceOrderChecks(array $productTypes, string $productTerms): void
    {
        $types = implode(', ', array_map(fn (string $type): string => "'{$type}'", $productTypes));

        DB::statement('ALTER TABLE payment_orders DROP CONSTRAINT payment_orders_product_type_check');
        DB::statement("ALTER TABLE payment_orders ADD CONSTRAINT payment_orders_product_type_check CHECK (product_type IN ({$types}))");
        DB::statement('ALTER TABLE payment_orders DROP CONSTRAINT payment_orders_terms_check');
        DB::statement(<<<SQL
            ALTER TABLE payment_orders ADD CONSTRAINT payment_orders_terms_check
            CHECK (
                {$productTerms}
                AND discount_vnd >= 0
                AND amount_vnd = list_price_vnd - discount_vnd
                AND amount_vnd > 0
                AND (status <> 'paid' OR paid_at IS NOT NULL)
                AND (status <> 'cancelled' OR cancelled_at IS NOT NULL)
                AND (status <> 'under_review' OR review_reason IS NOT NULL)
            )
            SQL);
    }
};
