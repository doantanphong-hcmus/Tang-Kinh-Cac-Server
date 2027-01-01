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
        Schema::create('articles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('author_id')->constrained('users')->cascadeOnDelete();
            $table->string('title', 200);
            $table->string('subtitle', 300)->default('');
            $table->text('body');
            // Derived from body on publish: search text and the two computed fields, so reads never parse markup.
            $table->text('plain_text');
            $table->string('excerpt', 300);
            $table->unsignedSmallInteger('reading_minutes');
            $table->unsignedBigInteger('cover_image_id')->nullable();
            $table->boolean('is_featured')->default(false);
            $table->string('idempotency_key', 100)->nullable();
            $table->timestampTz('published_at');
            $table->timestampsTz();

            $table->unique(['author_id', 'idempotency_key']);
            $table->index(['published_at', 'id']);
            $table->index(['author_id', 'published_at', 'id']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE articles ADD CONSTRAINT articles_content_check
            CHECK (CHAR_LENGTH(body) <= 50000 AND reading_minutes >= 1 AND BTRIM(title) <> '')
            SQL);

        Schema::create('article_images', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('article_id')->nullable()->constrained('articles')->cascadeOnDelete();
            // Public file name written into the body markup; the file lives at articles/<name> on the community disk.
            $table->string('name', 40)->unique();
            $table->string('mime_type', 32);
            $table->unsignedBigInteger('size');
            $table->timestampsTz();

            $table->index(['owner_id', 'article_id']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE article_images ADD CONSTRAINT article_images_metadata_check
            CHECK (
                name ~ '^[A-Za-z0-9_-]+\.(jpg|png|webp)$'
                AND size > 0 AND size <= 5242880
                AND mime_type IN ('image/jpeg', 'image/png', 'image/webp')
            )
            SQL);

        Schema::table('articles', function (Blueprint $table): void {
            $table->foreign('cover_image_id')->references('id')->on('article_images')->nullOnDelete();
        });

        Schema::create('article_comments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('article_id')->constrained('articles')->cascadeOnDelete();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body');
            // Kept on the row and changed with each vote, so ranking is an indexed sort; a deleted voter's vote stays counted.
            $table->unsignedInteger('like_count')->default(0);
            $table->unsignedInteger('dislike_count')->default(0);
            $table->double('score')->default(0);
            $table->timestampTz('hidden_at')->nullable();
            $table->timestampsTz();

            $table->index(['article_id', 'score', 'dislike_count', 'created_at', 'id']);
            $table->index('author_id');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE article_comments ADD CONSTRAINT article_comments_body_check
            CHECK (BTRIM(body) <> '' AND CHAR_LENGTH(body) <= 1000)
            SQL);

        Schema::create('article_comment_votes', function (Blueprint $table): void {
            $table->foreignId('comment_id')->constrained('article_comments')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->smallInteger('value');
            $table->timestampsTz();

            $table->primary(['comment_id', 'user_id']);
            $table->index('user_id');
        });

        DB::statement('ALTER TABLE article_comment_votes ADD CONSTRAINT article_comment_votes_value_check CHECK (value IN (-1, 1))');

        Schema::create('article_comment_reports', function (Blueprint $table): void {
            $table->foreignId('comment_id')->constrained('article_comments')->cascadeOnDelete();
            $table->foreignId('reporter_id')->constrained('users')->cascadeOnDelete();
            $table->enum('reason', ['spam', 'harassment', 'hate', 'spoiler', 'misinformation', 'other']);
            $table->string('detail', 500)->nullable();
            $table->timestampsTz();

            $table->primary(['comment_id', 'reporter_id']);
            $table->index('reporter_id');
        });

        Schema::create('article_progress', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('article_id')->constrained('articles')->cascadeOnDelete();
            $table->unsignedSmallInteger('percent');
            $table->timestampTz('updated_at');

            $table->primary(['user_id', 'article_id']);
            $table->index('article_id');
        });

        DB::statement('ALTER TABLE article_progress ADD CONSTRAINT article_progress_percent_check CHECK (percent <= 100)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('article_progress');
        Schema::dropIfExists('article_comment_reports');
        Schema::dropIfExists('article_comment_votes');
        Schema::dropIfExists('article_comments');
        Schema::table('articles', fn (Blueprint $table) => $table->dropForeign(['cover_image_id']));
        Schema::dropIfExists('article_images');
        Schema::dropIfExists('articles');
    }
};
