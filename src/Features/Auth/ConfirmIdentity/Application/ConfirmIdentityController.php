<?php

namespace Features\Auth\ConfirmIdentity\Application;

use App\Models\User;
use Dedoc\Scramble\Attributes\Group;
use Features\Auth\Shared\Support\EmailCode;
use Features\Auth\Shared\Support\IdentityConfirmation;
use Features\Auth\Shared\Support\IdentityProof;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

#[Group('Authentication')]
class ConfirmIdentityController
{
    public const string EMAIL_CODE_PURPOSE = 'confirm';

    public function __construct(
        private readonly IdentityProof $proofs,
    ) {}

    /**
     * List the ways the authenticated user can confirm their identity.
     *
     * One of `password`, `passkey`, `totp` and `email_code`, strongest first.
     */
    public function methods(Request $request): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => ['methods' => $this->proofs->methods($this->user($request))],
        ]);
    }

    /**
     * E-mail a six-digit confirmation code to the authenticated user.
     */
    public function sendEmailCode(Request $request): JsonResponse
    {
        EmailCode::send($this->user($request), self::EMAIL_CODE_PURPOSE);

        return response()->json([
            'status' => 'success',
            'message' => __('We sent a code to your e-mail address.'),
        ], Response::HTTP_ACCEPTED);
    }

    /**
     * Confirm the identity of the authenticated user.
     *
     * With a valid proof, the API token used for this request may perform
     * sensitive actions for the next minutes (`data.confirmed_until`).
     *
     * @throws ValidationException
     */
    public function confirm(ConfirmIdentityRequest $request): JsonResponse
    {
        $user = $this->user($request);
        $token = $user->currentAccessToken();

        if (! $token instanceof PersonalAccessToken || ! $this->proofs->verify($user, $request->proof(), self::EMAIL_CODE_PURPOSE)) {
            throw ValidationException::withMessages([
                'proof' => [__('We could not confirm that it is you.')],
            ]);
        }

        $until = IdentityConfirmation::confirm($token);

        return response()->json([
            'status' => 'success',
            'message' => __('Identity confirmed.'),
            'data' => ['confirmed_until' => $until->toIso8601String()],
        ]);
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
