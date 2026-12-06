<?php

namespace Features\Auth\Passkeys\Application;

use App\Models\User;
use Dedoc\Scramble\Attributes\Group;
use Features\Audit\Infrastructure\Support\AuditLogger;
use Features\Auth\Passkeys\Infrastructure\ChallengeStore;
use Features\Auth\Passkeys\Infrastructure\InvalidPasskeyException;
use Features\Auth\Passkeys\Infrastructure\WebAuthnServer;
use Features\Auth\Shared\Infrastructure\Eloquent\Models\Passkey;
use Features\Auth\Shared\Notifications\SignInMethodAddedNotification;
use Features\Auth\Shared\Resources\PasskeyResource;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

#[Group('Authentication')]
class StorePasskeyController
{
    /**
     * Add a passkey to the signed-in user.
     *
     * @throws ValidationException
     */
    public function __invoke(Request $request, WebAuthnServer $server, AuditLogger $audit): JsonResponse
    {
        $validated = $request->validate([
            'challenge_id' => ['required', 'string', 'max:100'],
            'credential' => ['required', 'array'],
            'name' => ['required', 'string', 'max:100'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $challenge = ChallengeStore::pull($validated['challenge_id'], ChallengeStore::REGISTRATION);

        try {
            if ($challenge === null || $challenge['user_id'] !== $user->id) {
                throw new InvalidPasskeyException('Unknown, used or expired challenge, or issued to another user.');
            }

            $verified = $server->verifyAttestation($validated['credential'], $challenge['challenge'], $user);

            if (Passkey::query()->where('credential_id', $verified['credential_id'])->exists()) {
                throw new InvalidPasskeyException('This credential is already registered.');
            }

            $passkey = new Passkey;
            $passkey->forceFill([...$verified, 'user_id' => $user->id, 'name' => $validated['name']])->save();
        } catch (InvalidPasskeyException|UniqueConstraintViolationException $e) {
            report($e);

            throw ValidationException::withMessages([
                'credential' => [__('This passkey could not be added. Please try again.')],
            ]);
        }

        $user->notify(new SignInMethodAddedNotification(__('a passkey (:name)', ['name' => $passkey->name])));
        $audit->action('auth.passkey.added', $passkey, ['name' => $passkey->name]);

        return $passkey->toResource(PasskeyResource::class)->additional([
            'status' => 'success',
            'message' => __('The passkey was added.'),
        ])->response()->setStatusCode(201);
    }
}
