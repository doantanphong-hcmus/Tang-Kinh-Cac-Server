<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ListCommunityPostsRequest;
use App\Http\Resources\Api\V1\CommunityNotificationCollection;
use App\Http\Resources\Api\V1\CommunityNotificationResource;
use App\Models\CommunityNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CommunityNotificationController extends Controller
{
    public function index(ListCommunityPostsRequest $request): CommunityNotificationCollection
    {
        return new CommunityNotificationCollection(CommunityNotification::query()
            ->visibleTo($request->user())
            ->with(['actor', 'post', 'comment'])
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($request->integer('per_page', 20)));
    }

    public function markRead(Request $request, CommunityNotification $notification): CommunityNotificationResource
    {
        abort_unless($notification->recipient_id === $request->user()->getKey(), 404);

        // Keep the first read time when marked again.
        $notification->read_at ??= now();
        $notification->save();

        return new CommunityNotificationResource($notification->load(['actor', 'post', 'comment']));
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $updatedCount = CommunityNotification::query()->visibleTo($request->user())
            ->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['data' => ['updated_count' => $updatedCount]]);
    }
}
