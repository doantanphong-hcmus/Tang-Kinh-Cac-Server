<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CommunityTopic;
use Illuminate\Http\JsonResponse;

final class CommunityTopicController extends Controller
{
    /**
     * Server-managed topics; small fixed list, so it is not paginated.
     */
    public function __invoke(): JsonResponse
    {
        return response()->json([
            'data' => CommunityTopic::query()->orderBy('name')->get(['slug', 'name']),
        ]);
    }
}
