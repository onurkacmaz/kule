<?php

namespace Features\Auth\Passkeys\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Auth\Login\Application\LoginUserHandler;
use Features\Auth\Login\Events\LoginSucceeded;
use Features\Auth\Passkeys\Infrastructure\InvalidPasskeyException;
use Features\Auth\Shared\Resources\UserResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

#[Group('Authentication')]
class PasskeyLoginController
{
    /**
     * Sign in with a passkey.
     *
     * A passkey is a second factor on its own (the device plus the person's
     * biometrics or PIN), so no two-factor code is asked.
     *
     * @throws ValidationException
     */
    public function __invoke(Request $request, PasskeyAssertions $assertions): JsonResponse
    {
        $validated = $request->validate([
            'challenge_id' => ['required', 'string', 'max:100'],
            'credential' => ['required', 'array'],
        ]);

        try {
            $user = $assertions->verifyFor(null, $validated['challenge_id'], $validated['credential']);
        } catch (InvalidPasskeyException $e) {
            report($e);

            throw ValidationException::withMessages([
                'credential' => [__('We could not sign you in with this passkey. Please try again.')],
            ]);
        }

        $token = LoginUserHandler::issueToken($user);

        LoginSucceeded::dispatch('passkey', $user, false);

        return $user->toResource(UserResource::class)->additional([
            'status' => 'success',
            'message' => __('User logged in successfully'),
            'data' => [
                'token' => $token,
                'two_factor_required' => false,
            ],
        ])->response()->setStatusCode(200);
    }
}
