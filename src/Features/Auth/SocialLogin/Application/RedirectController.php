<?php

namespace Features\Auth\SocialLogin\Application;

use App\Models\User;
use Dedoc\Scramble\Attributes\Group;
use Features\Auth\Shared\Support\IdentityConfirmation;
use Features\Auth\SocialLogin\Infrastructure\PkceState;
use Features\Auth\SocialLogin\Infrastructure\SocialProviders;
use Illuminate\Http\JsonResponse;
use Infrastructure\Http\ApiError;

#[Group('Authentication')]
class RedirectController
{
    /**
     * Start a Google or GitHub sign-in.
     *
     * Returns the provider's authorization `url` and the `state` the client
     * must check when the provider sends the person back to `redirect_uri`.
     * With `intent=connect`, the provider is linked to the signed-in user
     * instead; that needs a verified e-mail and a recent identity confirmation.
     */
    public function __invoke(RedirectRequest $request, string $provider, SocialProviders $providers): JsonResponse
    {
        abort_unless($providers->isEnabled($provider), 404);

        $userId = null;

        if ($request->intent() === 'connect') {
            /** @var User|null $user */
            $user = $request->user('sanctum');

            if ($user === null) {
                return ApiError::make('Unauthenticated.', 401);
            }

            if (! $user->hasVerifiedEmail()) {
                return ApiError::make('Your email address is not verified.', 403);
            }

            if (! IdentityConfirmation::isConfirmed($user->currentAccessToken())) {
                return ApiError::make('Confirm your identity to continue.', 423, [
                    'data' => ['confirmation_required' => true],
                ]);
            }

            $userId = $user->id;
        }

        $redirectUri = (string) $request->validated('redirect_uri');
        $issued = PkceState::issue($provider, $redirectUri, $request->intent(), $userId);

        return response()->json([
            'status' => 'success',
            'data' => [
                'url' => $providers->authorizeUrl($provider, $redirectUri, $issued['state'], $issued['challenge']),
                'state' => $issued['state'],
            ],
        ]);
    }
}
