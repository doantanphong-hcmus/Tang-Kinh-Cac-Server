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
        Schema::create('community_posts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('author_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('book_id')->nullable()->constrained('books')->nullOnDelete();
            $table->enum('status', ['draft', 'published'])->default('draft');
            $table->enum('visibility', ['public', 'private'])->default('public');
            $table->text('body')->nullable();
            $table->timestampTz('published_at')->nullable();
            $table->timestampsTz();

            $table->unique(['id', 'author_id']);
            $table->index(['status', 'visibility', 'published_at', 'id']);
            $table->index(['author_id', 'status', 'published_at', 'id']);
            $table->index('book_id');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE community_posts ADD CONSTRAINT community_posts_status_time_check
            CHECK (
                ((status = 'draft' AND published_at IS NULL) OR (status = 'published' AND published_at IS NOT NULL))
                AND (body IS NULL OR CHAR_LENGTH(body) <= 5000)
            )
            SQL);

        Schema::create('community_topics', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 80)->unique();
            $table->string('name', 100);
            $table->timestampsTz();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE community_topics ADD CONSTRAINT community_topics_slug_check
            CHECK (slug ~ '^[a-z0-9]+(-[a-z0-9]+)*$' AND BTRIM(name) <> '')
            SQL);

        Schema::create('community_post_topic', function (Blueprint $table): void {
            $table->foreignId('post_id')->constrained('community_posts')->cascadeOnDelete();
            $table->foreignId('topic_id')->constrained('community_topics')->cascadeOnDelete();

            $table->primary(['post_id', 'topic_id']);
            $table->index('topic_id');
        });

        Schema::create('community_post_images', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('post_id')->nullable();
            $table->string('storage_disk');
            $table->string('storage_path');
            $table->string('mime_type', 32);
            $table->unsignedBigInteger('size');
            $table->unsignedSmallInteger('sort_order')->nullable();
            $table->timestampsTz();

            $table->foreign(['post_id', 'owner_id'])
                ->references(['id', 'author_id'])
                ->on('community_posts')
                ->cascadeOnDelete();
            $table->unique(['storage_disk', 'storage_path']);
            $table->unique(['post_id', 'sort_order']);
            $table->index(['owner_id', 'post_id']);
            $table->index(['post_id', 'sort_order']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE community_post_images ADD CONSTRAINT community_post_images_metadata_check
            CHECK (
                size > 0 AND size <= 5242880
                AND mime_type IN ('image/jpeg', 'image/png', 'image/webp')
                AND storage_path = BTRIM(storage_path)
                AND storage_path <> ''
                AND storage_path !~ '(^/|(^|/)\.\.(/|$))'
                AND ((post_id IS NULL AND sort_order IS NULL) OR (post_id IS NOT NULL AND sort_order BETWEEN 0 AND 4))
            )
            SQL);

        Schema::create('community_comments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('post_id')->constrained('community_posts')->cascadeOnDelete();
            $table->foreignId('author_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->text('body')->nullable();
            $table->timestampTz('deleted_at')->nullable();
            $table->timestampsTz();

            $table->unique(['id', 'post_id']);
            $table->foreign(['parent_id', 'post_id'])
                ->references(['id', 'post_id'])
                ->on('community_comments')
                ->cascadeOnDelete();
            $table->index(['post_id', 'parent_id', 'created_at', 'id']);
            $table->index(['parent_id', 'created_at', 'id']);
            $table->index('author_id');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE community_comments ADD CONSTRAINT community_comments_content_check
            CHECK (
                (parent_id IS NULL OR parent_id <> id)
                AND (body IS NULL OR CHAR_LENGTH(body) <= 2000)
                AND (
                    (deleted_at IS NULL AND body IS NOT NULL AND BTRIM(body) <> '')
                    OR (deleted_at IS NOT NULL AND body IS NULL)
                )
            )
            SQL);

        Schema::create('community_post_likes', function (Blueprint $table): void {
            $table->foreignId('post_id')->constrained('community_posts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->primary(['post_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::create('community_comment_likes', function (Blueprint $table): void {
            $table->foreignId('comment_id')->constrained('community_comments')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->primary(['comment_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::create('community_post_saves', function (Blueprint $table): void {
            $table->foreignId('post_id')->constrained('community_posts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->primary(['post_id', 'user_id']);
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('community_post_reposts', function (Blueprint $table): void {
            $table->foreignId('post_id')->constrained('community_posts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->primary(['post_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::create('community_follows', function (Blueprint $table): void {
            $table->foreignId('follower_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('followed_id')->constrained('users')->cascadeOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->primary(['follower_id', 'followed_id']);
            $table->index('followed_id');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE community_follows ADD CONSTRAINT community_follows_not_self_check
            CHECK (follower_id <> followed_id)
            SQL);

        Schema::create('community_notifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('type', ['comment', 'reply', 'post_like', 'comment_like', 'repost', 'follow']);
            $table->foreignId('post_id')->nullable()->constrained('community_posts')->nullOnDelete();
            $table->foreignId('comment_id')->nullable()->constrained('community_comments')->nullOnDelete();
            $table->timestampTz('read_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['recipient_id', 'created_at', 'id']);
            $table->index(['recipient_id', 'read_at']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE community_notifications ADD CONSTRAINT community_notifications_not_self_check
            CHECK (actor_id IS NULL OR actor_id <> recipient_id)
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('community_notifications');
        Schema::dropIfExists('community_follows');
        Schema::dropIfExists('community_post_reposts');
        Schema::dropIfExists('community_post_saves');
        Schema::dropIfExists('community_comment_likes');
        Schema::dropIfExists('community_post_likes');
        Schema::dropIfExists('community_comments');
        Schema::dropIfExists('community_post_images');
        Schema::dropIfExists('community_post_topic');
        Schema::dropIfExists('community_topics');
        Schema::dropIfExists('community_posts');
    }
};
