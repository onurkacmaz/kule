<?php

namespace Features\Auth\SocialLogin\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Auth\SocialLogin\Infrastructure\PkceState;
use Features\Auth\SocialLogin\Infrastructure\SocialProviderException;
use Features\Auth\SocialLogin\Infrastructure\SocialProviders;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

#[Group('Authentication')]
class CallbackController
{
    /**
     * Finish a Google or GitHub sign-in with the code the provider returned.
     *
     * `data.result` is one of:
     * - `authenticated`: `data.token` is an API token; `data.new_user` tells
     *   whether the account was just created;
     * - `two_factor_required` (202): `data.token` is a challenge for `2fa/challenge`;
     * - `link_required`: an account already uses the address; `data.ticket`
     *   links it once the person proves it is theirs (`auth/oauth/link`);
     * - `connected`: the provider was linked to the signed-in user. A connect
     *   callback must carry the bearer token of the user who started it.
     *
     * @throws ValidationException
     */
    public function __invoke(CallbackRequest $request, string $provider, SocialProviders $providers, SocialSignIn $signIn): JsonResponse
    {
        abort_unless($providers->isEnabled($provider), 404);

        $state = PkceState::pull((string) $request->validated('state'));

        if ($state === null || $state['provider'] !== $provider || ! hash_equals($state['redirect_uri'], (string) $request->validated('redirect_uri'))) {
            throw ValidationException::withMessages(['state' => [__('This sign-in has expired. Please start again.')]]);
        }

        // A connect finishes only for the signed-in user who started it, so a
        // leaked state cannot link someone else's provider account.
        if ($state['intent'] === 'connect' && $request->user('sanctum')?->getAuthIdentifier() !== $state['user_id']) {
            throw ValidationException::withMessages(['state' => [__('This sign-in has expired. Please start again.')]]);
        }

        try {
            $account = $providers->userFromCode($provider, (string) $request->validated('code'), $state['redirect_uri'], $state['verifier']);
        } catch (SocialProviderException $e) {
            report($e);

            throw ValidationException::withMessages([
                'code' => [__(':provider did not accept the sign-in. Please try again.', ['provider' => SocialProviders::label($provider)])],
            ]);
        }

        return SocialSignInResponse::make($signIn->handle($account, $state), $provider);
    }
}
