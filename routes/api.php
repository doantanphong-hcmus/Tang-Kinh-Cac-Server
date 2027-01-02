<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\ArticleCommentController;
use App\Http\Controllers\Api\V1\ArticleController;
use App\Http\Controllers\Api\V1\ArticleImageController;
use App\Http\Controllers\Api\V1\ArticleWriterController;
use App\Http\Controllers\Api\V1\AudiobookDescriptorController;
use App\Http\Controllers\Api\V1\AudioTrackController;
use App\Http\Controllers\Api\V1\AudioTrackStreamController;
use App\Http\Controllers\Api\V1\BookController;
use App\Http\Controllers\Api\V1\CommunityCommentController;
use App\Http\Controllers\Api\V1\CommunityNotificationController;
use App\Http\Controllers\Api\V1\CommunityPostController;
use App\Http\Controllers\Api\V1\CommunityPostImageController;
use App\Http\Controllers\Api\V1\CommunityProfileController;
use App\Http\Controllers\Api\V1\CommunityTopicController;
use App\Http\Controllers\Api\V1\CurrentUserController;
use App\Http\Controllers\Api\V1\EpubDescriptorController;
use App\Http\Controllers\Api\V1\GenreController;
use App\Http\Controllers\Api\V1\IsbnLookupController;
use App\Http\Controllers\Api\V1\LoginController;
use App\Http\Controllers\Api\V1\LogoutController;
use App\Http\Controllers\Api\V1\MediaDownloadController;
use App\Http\Controllers\Api\V1\PaymentOrderController;
use App\Http\Controllers\Api\V1\PaymentQuoteController;
use App\Http\Controllers\Api\V1\ProfileImageController;
use App\Http\Controllers\Api\V1\ReaderEntitlementController;
use App\Http\Controllers\Api\V1\RegisterController;
use App\Http\Controllers\Api\V1\SepayWebhookController;
use App\Http\Controllers\Api\V1\SocialLoginController;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn (): JsonResponse => response()->json([
    'data' => [
        'status' => 'ok',
    ],
]))->name('health');

Route::post('/auth/register', RegisterController::class)
    ->middleware('throttle:register')
    ->name('auth.register');

Route::post('/auth/login', LoginController::class)
    ->middleware('throttle:login')
    ->name('auth.login');

Route::post('/auth/social/{provider}', SocialLoginController::class)
    ->middleware('throttle:login')
    ->name('auth.social');

// Server-to-server: authenticated by the SePay API key inside the request, not Sanctum.
Route::post('/payments/sepay/webhook', SepayWebhookController::class)->name('payments.sepay.webhook');

Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('/auth/me', CurrentUserController::class)->name('auth.me');
    Route::post('/auth/logout', LogoutController::class)->name('auth.logout');
    Route::get('/books', [BookController::class, 'index'])->name('books.index');
    // Rate-limited inside the controller: only valid ISBNs count toward the 5 per minute.
    Route::post('/books/isbn-lookup', IsbnLookupController::class)->name('books.isbn-lookup');
    Route::get('/books/{book}/audiobook', AudiobookDescriptorController::class)
        ->name('books.audiobook.show');
    Route::get('/books/{book}/audio-tracks', AudioTrackController::class)
        ->name('books.audio-tracks.index');
    Route::get('/books/{book}/epub', EpubDescriptorController::class)->name('books.epub.show');
    Route::get('/books/{book}', [BookController::class, 'show'])->name('books.show');
    Route::get('/genres', [GenreController::class, 'index'])->name('genres.index');
    Route::get('/payments/quote', [PaymentQuoteController::class, 'show'])
        ->middleware('throttle:promo-quote')->name('payments.quote');
    Route::get('/payments/vip-packages', [PaymentQuoteController::class, 'vipPackages'])
        ->name('payments.vip-packages');
    Route::get('/payments/orders', [PaymentOrderController::class, 'index'])->name('payments.orders.index');
    Route::post('/payments/top-ups', [PaymentOrderController::class, 'topUp'])
        ->middleware('throttle:10,1,payment-orders')->name('payments.top-ups.store');
    Route::post('/payments/purchases', [PaymentOrderController::class, 'purchase'])
        ->middleware('throttle:10,1,payment-orders')->name('payments.purchases.store');
    Route::get('/payments/orders/{reference}', [PaymentOrderController::class, 'show'])->name('payments.orders.show');
    // Shares the create bucket, so create-and-cancel loops are limited together.
    Route::post('/payments/orders/{reference}/cancel', [PaymentOrderController::class, 'cancel'])
        ->middleware('throttle:10,1,payment-orders')->name('payments.orders.cancel');
    Route::get('/me/library', [ReaderEntitlementController::class, 'library'])->name('me.library');
    Route::get('/me/membership', [ReaderEntitlementController::class, 'membership'])->name('me.membership');
    Route::get('/me/wallet', [ReaderEntitlementController::class, 'wallet'])->name('me.wallet');
    Route::get('/me/wallet/entries', [ReaderEntitlementController::class, 'walletEntries'])->name('me.wallet.entries');
    Route::get('/genres/{genre}/books', [GenreController::class, 'books'])->name('genres.books.index');

    foreach (['avatar', 'cover'] as $kind) {
        // POST, not PUT: PHP does not parse multipart bodies on PUT.
        Route::post("/me/{$kind}", [ProfileImageController::class, 'update'])
            ->defaults('kind', $kind)->middleware('throttle:10,1,profile-images')->name("me.{$kind}.update");
        Route::delete("/me/{$kind}", [ProfileImageController::class, 'destroy'])
            ->defaults('kind', $kind)->middleware('throttle:30,1')->name("me.{$kind}.destroy");
    }

    Route::get('/community/me/posts', [CommunityPostController::class, 'myPosts'])->name('community.me.posts');
    Route::get('/community/me/drafts', [CommunityPostController::class, 'drafts'])->name('community.me.drafts');
    Route::get('/community/me/saved-posts', [CommunityPostController::class, 'savedPosts'])->name('community.me.saved-posts');
    Route::get('/community/users/{user}/posts', [CommunityPostController::class, 'authorPosts'])->name('community.users.posts');
    Route::get('/community/users/{user}', [CommunityProfileController::class, 'show'])->name('community.users.show');
    Route::put('/community/users/{user}/follow', [CommunityProfileController::class, 'follow'])
        ->middleware('throttle:30,1')->name('community.users.follow');
    Route::delete('/community/users/{user}/follow', [CommunityProfileController::class, 'unfollow'])
        ->middleware('throttle:30,1')->name('community.users.unfollow');
    Route::get('/community/following-feed', [CommunityPostController::class, 'followingFeed'])
        ->name('community.following-feed');
    // Discovery has no personalised ranking in this release; it is the public feed under a second entry point.
    Route::get('/community/discover', [CommunityPostController::class, 'index'])->name('community.discover');
    Route::get('/community/notifications', [CommunityNotificationController::class, 'index'])
        ->name('community.notifications.index');
    Route::patch('/community/notifications/{notification}/read', [CommunityNotificationController::class, 'markRead'])
        ->middleware('throttle:30,1')->name('community.notifications.read');
    Route::post('/community/notifications/read-all', [CommunityNotificationController::class, 'markAllRead'])
        ->middleware('throttle:30,1')->name('community.notifications.read-all');
    Route::get('/community/search', [CommunityPostController::class, 'search'])->name('community.search');
    Route::get('/community/topics', CommunityTopicController::class)->name('community.topics.index');
    Route::get('/community/topics/{topic:slug}/posts', [CommunityPostController::class, 'topicPosts'])
        ->name('community.topics.posts');
    Route::post('/community/post-images', [CommunityPostImageController::class, 'store'])
        // Own prefix: plain throttle keys only by user, so uploads would otherwise share the 30/min write bucket.
        ->middleware('throttle:10,1,community-images')->name('community.images.store');
    Route::get('/community/post-images/{image}/download', [CommunityPostImageController::class, 'download'])
        ->name('community.images.download');
    Route::delete('/community/post-images/{image}', [CommunityPostImageController::class, 'destroy'])
        ->middleware('throttle:30,1')->name('community.images.destroy');
    Route::get('/community/posts', [CommunityPostController::class, 'index'])->name('community.posts.index');
    Route::post('/community/posts', [CommunityPostController::class, 'store'])
        ->middleware('throttle:30,1')->name('community.posts.store');
    Route::get('/community/posts/{post}', [CommunityPostController::class, 'show'])->name('community.posts.show');
    Route::patch('/community/posts/{post}', [CommunityPostController::class, 'update'])
        ->middleware('throttle:30,1')->name('community.posts.update');
    Route::delete('/community/posts/{post}', [CommunityPostController::class, 'destroy'])
        ->middleware('throttle:30,1')->name('community.posts.destroy');
    Route::get('/community/posts/{post}/comments', [CommunityCommentController::class, 'index'])
        ->name('community.posts.comments.index');
    Route::post('/community/posts/{post}/comments', [CommunityCommentController::class, 'store'])
        ->middleware('throttle:30,1')->name('community.posts.comments.store');
    Route::get('/community/comments/{comment}/replies', [CommunityCommentController::class, 'replies'])
        ->name('community.comments.replies');
    Route::patch('/community/comments/{comment}', [CommunityCommentController::class, 'update'])
        ->middleware('throttle:30,1')->name('community.comments.update');
    Route::delete('/community/comments/{comment}', [CommunityCommentController::class, 'destroy'])
        ->middleware('throttle:30,1')->name('community.comments.destroy');
    Route::put('/community/comments/{comment}/like', [CommunityCommentController::class, 'like'])
        ->middleware('throttle:30,1')->name('community.comments.like');
    Route::delete('/community/comments/{comment}/like', [CommunityCommentController::class, 'unlike'])
        ->middleware('throttle:30,1')->name('community.comments.unlike');

    foreach (['like' => 'likes', 'save' => 'saves', 'repost' => 'reposts'] as $action => $relation) {
        Route::put("/community/posts/{post}/{$action}", [CommunityPostController::class, 'addInteraction'])
            ->defaults('relation', $relation)->middleware('throttle:30,1')->name("community.posts.{$action}");
        Route::delete("/community/posts/{post}/{$action}", [CommunityPostController::class, 'removeInteraction'])
            ->defaults('relation', $relation)->middleware('throttle:30,1')->name("community.posts.un{$action}");
    }
    Route::get('/articles', [ArticleController::class, 'index'])->name('articles.index');
    Route::get('/articles/featured', [ArticleController::class, 'featured'])->name('articles.featured');
    Route::get('/articles/following', [ArticleController::class, 'following'])->name('articles.following');
    Route::get('/articles/search', [ArticleController::class, 'search'])
        ->middleware('throttle:60,1,article-search')->name('articles.search');
    Route::get('/articles/writers', [ArticleWriterController::class, 'search'])
        ->middleware('throttle:60,1,article-search')->name('articles.writers.search');
    Route::get('/articles/writers/suggested', [ArticleWriterController::class, 'suggested'])
        ->name('articles.writers.suggested');
    Route::get('/articles/{article}', [ArticleController::class, 'show'])->whereNumber('article')->name('articles.show');
    Route::post('/articles', [ArticleController::class, 'store'])
        ->middleware('throttle:10,60,article-publish')->name('articles.store');
    Route::patch('/articles/{article}', [ArticleController::class, 'update'])
        ->whereNumber('article')->middleware('throttle:30,1,article-interactions')->name('articles.update');
    Route::put('/articles/{article}/visibility', [ArticleController::class, 'setVisibility'])
        ->whereNumber('article')->middleware('throttle:30,1,article-interactions')->name('articles.visibility');
    Route::delete('/articles/{article}', [ArticleController::class, 'destroy'])
        ->whereNumber('article')->middleware('throttle:30,1,article-interactions')->name('articles.destroy');
    Route::post('/article-images', [ArticleImageController::class, 'store'])
        ->middleware('throttle:10,1,article-images')->name('article-images.store');
    Route::get('/articles/{article}/comments', [ArticleCommentController::class, 'index'])
        ->whereNumber('article')->name('articles.comments.index');
    Route::post('/articles/{article}/comments', [ArticleCommentController::class, 'store'])
        ->whereNumber('article')->middleware('throttle:30,1,article-interactions')->name('articles.comments.store');
    Route::put('/article-comments/{comment}/vote', [ArticleCommentController::class, 'vote'])
        ->whereNumber('comment')->middleware('throttle:30,1,article-interactions')->name('article-comments.vote');
    Route::delete('/article-comments/{comment}/vote', [ArticleCommentController::class, 'unvote'])
        ->whereNumber('comment')->middleware('throttle:30,1,article-interactions')->name('article-comments.unvote');
    Route::post('/article-comments/{comment}/reports', [ArticleCommentController::class, 'report'])
        ->whereNumber('comment')->middleware('throttle:30,1,article-interactions')->name('article-comments.report');
    Route::put('/me/article-progress/{article}', [ArticleController::class, 'saveProgress'])
        ->whereNumber('article')->middleware('throttle:60,1,article-progress')->name('me.article-progress.update');
});

Route::get('/media/{file}/download', MediaDownloadController::class)
    ->middleware('signed')
    ->name('media.download');

Route::get('/audio-tracks/{track}/stream', AudioTrackStreamController::class)
    ->middleware('signed')
    ->name('audio-tracks.stream');

foreach (['avatar', 'cover'] as $kind) {
    Route::get("/users/{user}/{$kind}", [ProfileImageController::class, 'show'])
        ->defaults('kind', $kind)->middleware('signed:relative')->name("users.{$kind}.show");
}

// Signed path-only link without expiry, like avatars: the app's image loader sends no bearer token.
Route::get('/article-images/{image}', [ArticleImageController::class, 'show'])
    ->middleware('signed:relative')->name('article-images.show');
