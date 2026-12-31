<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Auth\LoginWithSocialAccount;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\SocialLoginRequest;
use App\Http\Resources\Api\V1\UserResource;
use App\SocialProvider;
use Illuminate\Http\JsonResponse;

final class SocialLoginController extends Controller
{
    public function __invoke(SocialLoginRequest $request, SocialProvider $provider, LoginWithSocialAccount $loginWithSocialAccount): JsonResponse
    {
        $result = $loginWithSocialAccount->handle(
            $provider,
            $request->string('token')->toString(),
            $request->string('device_name')->toString(),
        );

        return response()->json([
            'data' => [
                'token' => $result['token'],
                'token_type' => 'Bearer',
                'user' => UserResource::make($result['user'])->resolve($request),
            ],
        ]);
    }
}
