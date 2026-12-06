<?php

namespace Features\Auth\SignInMethods\Application;

use App\Models\User;
use Dedoc\Scramble\Attributes\Group;
use Features\Auth\Shared\Infrastructure\Eloquent\Models\SocialIdentity;
use Features\Auth\Shared\Resources\PasskeyResource;
use Features\Auth\SocialLogin\Infrastructure\SocialProviders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Authentication')]
class SignInMethodsController
{
    /**
     * Every way the signed-in user can sign in: password, passkeys and
     * connected providers, plus the providers they could still connect.
     */
    public function __invoke(Request $request, SocialProviders $providers): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'status' => 'success',
            'data' => [
                'has_password' => $user->hasPassword(),
                'email_verified' => $user->hasVerifiedEmail(),
                'two_factor_enabled' => $user->hasTwoFactorEnabled(),
                'passkeys' => PasskeyResource::collection($user->passkeys()->oldest()->get())->resolve($request),
                'providers' => $user->socialIdentities()->oldest()->get()->map(fn (SocialIdentity $identity) => [
                    'provider' => $identity->provider,
                    'email' => $identity->email,
                    'connected_at' => $identity->created_at,
                ])->all(),
                'available_providers' => $providers->enabled(),
            ],
        ]);
    }
}
