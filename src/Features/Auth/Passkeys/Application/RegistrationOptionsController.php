<?php

namespace Features\Auth\Passkeys\Application;

use App\Models\User;
use Dedoc\Scramble\Attributes\Group;
use Features\Auth\Passkeys\Infrastructure\ChallengeStore;
use Features\Auth\Passkeys\Infrastructure\WebAuthnServer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Authentication')]
class RegistrationOptionsController
{
    /**
     * Start adding a passkey.
     *
     * Pass `data.options` to navigator.credentials.create() and send the
     * answer to `auth/passkeys` with `data.challenge_id`.
     */
    public function __invoke(Request $request, WebAuthnServer $server): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $challenge = random_bytes(32);

        return response()->json([
            'status' => 'success',
            'data' => [
                'challenge_id' => ChallengeStore::put(ChallengeStore::REGISTRATION, $challenge, $user->id),
                'options' => $server->creationOptions($user, $challenge),
            ],
        ]);
    }
}
