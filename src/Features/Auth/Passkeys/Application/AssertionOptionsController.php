<?php

namespace Features\Auth\Passkeys\Application;

use App\Models\User;
use Dedoc\Scramble\Attributes\Group;
use Features\Auth\Passkeys\Infrastructure\ChallengeStore;
use Features\Auth\Passkeys\Infrastructure\WebAuthnServer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Authentication')]
class AssertionOptionsController
{
    /**
     * Start a passkey sign-in or identity proof.
     *
     * Pass `data.options` to navigator.credentials.get() and send the answer
     * back with `data.challenge_id`. Signed out, any passkey of this site is
     * offered; with a bearer token, only that user's passkeys.
     */
    public function __invoke(Request $request, WebAuthnServer $server): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user('sanctum');
        $challenge = random_bytes(32);

        return response()->json([
            'status' => 'success',
            'data' => [
                'challenge_id' => ChallengeStore::put(ChallengeStore::ASSERTION, $challenge, $user?->id),
                'options' => $server->requestOptions($challenge, $user),
            ],
        ]);
    }
}
