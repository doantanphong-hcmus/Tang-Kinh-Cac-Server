<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ListCommunityPostsRequest;
use App\Http\Resources\Api\V1\MembershipResource;
use App\Http\Resources\Api\V1\OwnedBookCollection;
use App\Models\BookOwnership;
use Illuminate\Http\Request;

/**
 * What the reader has bought: owned books and VIP membership. Both read only the signed-in reader's rows.
 */
final class ReaderEntitlementController extends Controller
{
    public function library(ListCommunityPostsRequest $request): OwnedBookCollection
    {
        return new OwnedBookCollection(BookOwnership::query()
            ->whereBelongsTo($request->user())
            ->whereNull('revoked_at')
            ->with(['book', 'order'])
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($request->integer('per_page', 20)));
    }

    public function membership(Request $request): MembershipResource
    {
        return new MembershipResource($request->user()->load([
            'vipPeriods' => fn ($periods) => $periods->with('order')->orderByDesc('starts_at')->orderByDesc('id'),
        ]));
    }
}
