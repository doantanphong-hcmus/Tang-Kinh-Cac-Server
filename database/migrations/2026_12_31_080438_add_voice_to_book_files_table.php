<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Synthesized audiobook voices: each voice is its own ordered set of tracks for the same book.
 * A null voice is a human recording.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('book_files', function (Blueprint $table): void {
            $table->string('voice')->nullable();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE book_files
            ADD CONSTRAINT book_files_voice_check CHECK (
                voice IS NULL
                OR (
                    type = 'audio'
                    AND voice IN ('north_male', 'north_female', 'central_male', 'central_female', 'south_male', 'south_female')
                )
            )
            SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE book_files DROP CONSTRAINT book_files_voice_check');

        Schema::table('book_files', function (Blueprint $table): void {
            $table->dropColumn('voice');
        });
    }
};
