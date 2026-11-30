<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\CommunityProfileResource;
use App\Models\CommunityNotification;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CommunityProfileController extends Controller
{
    public function show(Request $request, User $user): CommunityProfileResource
    {
        return $this->profileFor($user, $request->user());
    }

    public function follow(Request $request, User $user): CommunityProfileResource
    {
        if ($user->is($request->user())) {
            throw ValidationException::withMessages(['user' => 'You cannot follow yourself.']);
        }

        DB::transaction(function () use ($request, $user): void {
            $inserted = DB::table('community_follows')->insertOrIgnore([
                'follower_id' => $request->user()->getKey(),
                'followed_id' => $user->getKey(),
            ]);

            if ($inserted > 0) {
                CommunityNotification::send($user->getKey(), $request->user(), 'follow');
            }
        });

        return $this->profileFor($user, $request->user());
    }

    public function unfollow(Request $request, User $user): CommunityProfileResource
    {
        $user->followers()->detach($request->user()->getKey());

        return $this->profileFor($user, $request->user());
    }

    private function profileFor(User $user, User $viewer): CommunityProfileResource
    {
        return new CommunityProfileResource(User::query()
            ->withCount(['followers as follower_count', 'following as following_count'])
            // Pivot column, not users.id: the self-join aliases the related users table.
            ->withExists(['followers as is_following' => fn (Builder $followers): Builder => $followers
                ->where('community_follows.follower_id', $viewer->getKey())])
            ->findOrFail($user->getKey()));
    }
}
