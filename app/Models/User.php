<?php

declare(strict_types=1);

namespace App\Models;

use App\UserRole;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property Carbon $birth_date
 * @property UserRole $role
 * @property Carbon|null $vip_expires_at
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

    public function ownsBook(Book $book): bool
    {
        return BookOwnership::query()
            ->where('user_id', $this->id)
            ->where('book_id', $book->id)
            ->whereNull('revoked_at')
            ->exists();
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
        ];
    }
}
