<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Money records use restrictOnDelete: evidence of a payment must never vanish with a user, book, or order.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('payment_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('reference', 32)->unique();
            $table->enum('product_type', ['book', 'vip_package']);
            $table->foreignId('book_id')->nullable()->constrained('books')->restrictOnDelete();
            $table->string('vip_package_code', 32)->nullable();
            $table->string('product_name');
            $table->unsignedInteger('list_price_vnd');
            $table->unsignedInteger('discount_vnd')->default(0);
            $table->string('discount_reason')->nullable();
            $table->unsignedInteger('amount_vnd');
            $table->unsignedSmallInteger('vip_duration_days')->nullable();
            $table->enum('status', ['pending', 'paid', 'expired', 'cancelled', 'under_review'])->default('pending');
            $table->enum('review_reason', ['amount_mismatch', 'late', 'already_owned', 'order_closed'])->nullable();
            $table->enum('refund_status', ['none', 'pending', 'completed'])->default('none');
            $table->timestampTz('expires_at');
            $table->timestampTz('paid_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->timestampsTz();

            $table->index(['user_id', 'created_at', 'id']);
            $table->index(['status', 'expires_at']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE payment_orders ADD CONSTRAINT payment_orders_terms_check
            CHECK (
                (
                    (product_type = 'book' AND book_id IS NOT NULL AND vip_package_code IS NULL AND vip_duration_days IS NULL)
                    OR (product_type = 'vip_package' AND book_id IS NULL AND vip_package_code IS NOT NULL AND vip_duration_days IS NOT NULL AND vip_duration_days > 0)
                )
                AND discount_vnd >= 0
                AND amount_vnd = list_price_vnd - discount_vnd
                AND amount_vnd > 0
                AND (status <> 'paid' OR paid_at IS NOT NULL)
                AND (status <> 'cancelled' OR cancelled_at IS NOT NULL)
                AND (status <> 'under_review' OR review_reason IS NOT NULL)
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE INDEX payment_orders_pending_product_index
            ON payment_orders (user_id, product_type, book_id, vip_package_code)
            WHERE status = 'pending'
            SQL);

        Schema::create('payment_transactions', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 32);
            $table->string('provider_transaction_id', 64);
            $table->string('gateway', 64)->nullable();
            $table->timestampTz('transaction_date');
            $table->string('account_number', 64)->nullable();
            $table->string('sub_account', 64)->nullable();
            $table->enum('transfer_type', ['in', 'out']);
            $table->unsignedBigInteger('amount_vnd');
            $table->text('content')->nullable();
            $table->string('bank_reference', 128)->nullable();
            $table->jsonb('raw_payload');
            $table->foreignId('matched_order_id')->nullable()->constrained('payment_orders')->restrictOnDelete();
            // Null until processed; outgoing transfers stay null because they are stored, not matched.
            $table->enum('match_status', [
                'matched', 'unmatched', 'amount_mismatch', 'late', 'already_owned',
                'order_closed', 'recipient_mismatch', 'ambiguous_reference', 'resolved',
            ])->nullable();
            $table->timestampsTz();

            $table->unique(['provider', 'provider_transaction_id']);
            $table->index('matched_order_id');
            $table->index(['match_status', 'created_at']);
        });

        Schema::create('payment_refunds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('payment_orders')->restrictOnDelete();
            $table->foreignId('transaction_id')->nullable()->constrained('payment_transactions')->restrictOnDelete();
            $table->unsignedInteger('amount_vnd');
            $table->enum('status', ['pending', 'completed'])->default('pending');
            $table->boolean('revoke_access')->default(false);
            $table->text('note');
            $table->string('bank_reference', 128)->nullable();
            $table->string('recorded_by', 100);
            $table->timestampTz('completed_at')->nullable();
            $table->timestampsTz();

            $table->index('order_id');
            $table->index('transaction_id');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE payment_refunds ADD CONSTRAINT payment_refunds_amount_status_check
            CHECK (
                amount_vnd > 0
                AND BTRIM(recorded_by) <> ''
                AND ((status = 'pending' AND completed_at IS NULL) OR (status = 'completed' AND completed_at IS NOT NULL))
            )
            SQL);

        Schema::create('book_ownerships', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('book_id')->constrained('books')->restrictOnDelete();
            // Nullable: support may grant a book with no order.
            $table->foreignId('order_id')->nullable()->unique()->constrained('payment_orders')->restrictOnDelete();
            $table->timestampTz('revoked_at')->nullable();
            $table->foreignId('revoked_by_refund_id')->nullable()->constrained('payment_refunds')->restrictOnDelete();
            $table->timestampsTz();

            $table->index(['book_id', 'user_id']);
        });

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX book_ownerships_live_unique
            ON book_ownerships (user_id, book_id)
            WHERE revoked_at IS NULL
            SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE book_ownerships ADD CONSTRAINT book_ownerships_revocation_check
            CHECK (revoked_by_refund_id IS NULL OR revoked_at IS NOT NULL)
            SQL);

        Schema::create('vip_periods', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('order_id')->unique()->constrained('payment_orders')->restrictOnDelete();
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();

            $table->index(['user_id', 'starts_at']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE vip_periods ADD CONSTRAINT vip_periods_range_check
            CHECK (ends_at > starts_at)
            SQL);

        // shortcut: append-only is enforced by the application, not a trigger; add a trigger if anything but the support commands writes here.
        Schema::create('payment_resolutions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('transaction_id')->nullable()->constrained('payment_transactions')->restrictOnDelete();
            $table->foreignId('order_id')->nullable()->constrained('payment_orders')->restrictOnDelete();
            $table->string('action', 32);
            $table->text('note');
            $table->string('recorded_by', 100);
            $table->timestampTz('created_at')->useCurrent();

            $table->index('transaction_id');
            $table->index('order_id');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE payment_resolutions ADD CONSTRAINT payment_resolutions_target_check
            CHECK (
                (transaction_id IS NOT NULL OR order_id IS NOT NULL)
                AND BTRIM(action) <> ''
                AND BTRIM(recorded_by) <> ''
            )
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payment_resolutions');
        Schema::dropIfExists('vip_periods');
        Schema::dropIfExists('book_ownerships');
        Schema::dropIfExists('payment_refunds');
        Schema::dropIfExists('payment_transactions');
        Schema::dropIfExists('payment_orders');
    }
};
