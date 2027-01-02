<?php

declare(strict_types=1);

namespace App\Models;

use App\UserRole;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property Carbon|null $birth_date
 * @property UserRole $role
 * @property Carbon|null $vip_expires_at
 * @property int $balance_vnd
 * @property string|null $avatar_path
 * @property string|null $cover_path
 */
#[Fillable([
    'full_name',
    'username',
    'username_normalized',
    'birth_date',
    'phone_number',
    'email',
    'password',
])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    public function hasActiveVip(): bool
    {
        return $this->vip_expires_at?->isFuture() === true;
    }

    /**
     * @param  'avatar'|'cover'  $kind
     */
    public function profileImageUrl(string $kind): ?string
    {
        $path = $this->{"{$kind}_path"};

        if ($path === null) {
            return null;
        }

        // Signed path-only and without expiry, so the link survives host changes and needs no bearer token;
        // v changes per upload so caches never show a replaced image.
        return url(URL::signedRoute("users.{$kind}.show", ['user' => $this->id, 'v' => substr(md5($path), 0, 8)], absolute: false));
    }

    public function ownsBook(Book $book): bool
    {
        return BookOwnership::query()
            ->where('user_id', $this->id)
            ->where('book_id', $book->id)
            ->whereNull('revoked_at')
            ->exists();
    }

    /** @return HasMany<Article, $this> */
    public function articles(): HasMany
    {
        return $this->hasMany(Article::class, 'author_id');
    }

    /** @return HasMany<SocialAccount, $this> */
    public function socialAccounts(): HasMany
    {
        return $this->hasMany(SocialAccount::class);
    }

    /** @return HasMany<VipPeriod, $this> */
    public function vipPeriods(): HasMany
    {
        return $this->hasMany(VipPeriod::class);
    }

    /** @return BelongsToMany<User, $this> */
    public function followers(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'community_follows', 'followed_id', 'follower_id');
    }

    /** @return BelongsToMany<User, $this> */
    public function following(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'community_follows', 'follower_id', 'followed_id');
    }

    /**
     * Adds article_count (articles the viewer may see) and is_following (the viewer follows this user).
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    #[Scope]
    protected function withWriterFields(Builder $query, User $viewer): Builder
    {
        return $query
            ->addSelect(['article_count' => Article::query()
                ->visibleTo($viewer)
                ->selectRaw('count(*)')
                ->whereColumn('articles.author_id', 'users.id')])
            // Pivot column, not users.id: the self-join aliases the related users table.
            ->withExists(['followers as is_following' => fn (Builder $followers): Builder => $followers
                ->where('community_follows.follower_id', $viewer->getKey())]);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'birth_date' => 'date',
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'vip_expires_at' => 'datetime',
            'balance_vnd' => 'integer',
        ];
    }
}
