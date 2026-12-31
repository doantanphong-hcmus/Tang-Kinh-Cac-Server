<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Book and genre texts in the reader's language: {"zh": {"synopsis": "…"}, "ko": {…}, "ja": {…}}.
 * Vietnamese stays in the existing columns and is the fallback for any missing translation.
 */
return new class extends Migration
{
    public function up(): void
    {
        // shortcut: one JSON column, no per-field search or admin editing; move to a translations table if editors need to manage them.
        Schema::table('books', function (Blueprint $table): void {
            $table->jsonb('translations')->nullable();
        });

        Schema::table('genres', function (Blueprint $table): void {
            $table->jsonb('translations')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('genres', function (Blueprint $table): void {
            $table->dropColumn('translations');
        });

        Schema::table('books', function (Blueprint $table): void {
            $table->dropColumn('translations');
        });
    }
};
