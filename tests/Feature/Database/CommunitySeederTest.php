<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\CommunityComment;
use App\Models\CommunityNotification;
use App\Models\CommunityPost;
use App\Models\CommunityPostImage;
use App\Models\User;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\CommunitySeeder;
use Database\Seeders\CommunityTopicSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class CommunitySeederTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_it_replaces_the_feed_with_the_fixed_demo_posts(): void
    {
        config()->set('seeding.demo_password_hash', Hash::make('12345678'));
        Storage::fake('community');
        Storage::disk('community')->put('images/demo/mai-anh-tu-quan-cham-thi.png', (string) file_get_contents(base_path('tests/Fixtures/sample.jpg')));
        $oldPost = CommunityPost::factory()->create();
        $this->seed([UserSeeder::class, CatalogSeeder::class, CommunityTopicSeeder::class]);

        $this->seed(CommunitySeeder::class);
        $this->seed(CommunitySeeder::class);

        $this->assertModelMissing($oldPost);
        $this->assertSame(51, CommunityPost::query()->where('status', 'published')->count());

        $latest = CommunityPost::query()->latest('published_at')->firstOrFail();
        $this->assertSame('Quan chấm thi mà có tâm như tôi, khéo cả triều đình còn mỗi nhà vua đi làm.', $latest->body);
        $this->assertSame('Mai Anh Tú', User::query()->findOrFail($latest->author_id)->full_name);
        $this->assertSame('2026-12-17', $latest->published_at->timezone('Asia/Ho_Chi_Minh')->toDateString());
        $image = $latest->images()->sole();
        $this->assertSame(['images/demo/mai-anh-tu-quan-cham-thi.png', 'image/jpeg', $latest->author_id], [$image->storage_path, $image->mime_type, $image->owner_id]);
        $this->assertSame(1, CommunityPostImage::query()->count());

        $others = CommunityPost::query()->whereKeyNot($latest->getKey())->pluck('published_at');
        $this->assertSame(50, $others->count());
        $this->assertTrue($others->every(fn (Carbon $publishedAt): bool => $publishedAt->timezone('Asia/Ho_Chi_Minh')->between('2026-09-22', '2026-12-10 23:59:59')));

        $comments = CommunityComment::query()->where('post_id', $latest->getKey())->with('author')->get()->keyBy('author.username');
        $this->assertSame('Huynh đài thật là gắt quá gắt quá đó hả kkk', $comments['dongta']->body);
        $this->assertNull($comments['dongta']->parent_id);
        $this->assertSame('Nát !', $comments['quachgia']->body);
        $this->assertSame($comments['dongta']->getKey(), $comments['taydoc']->parent_id);
        $this->assertSame($comments['dongta']->getKey(), $comments['baccai']->parent_id);

        $vip = User::query()->where('email', 'vip@example.test')->sole();
        $vipNotifications = CommunityNotification::query()->where('recipient_id', $vip->getKey())->get();
        $this->assertEqualsCanonicalizing(
            ['comment', 'reply', 'post_like', 'comment_like', 'repost', 'follow'],
            $vipNotifications->pluck('type')->unique()->values()->all(),
        );
        $this->assertSame(4, $vipNotifications->whereNull('read_at')->count());
        $this->assertTrue($vipNotifications->every(fn (CommunityNotification $notification): bool => $notification->isAvailable()));
        $this->assertSame(0, CommunityNotification::query()->whereColumn('recipient_id', 'actor_id')->count());
    }
}
