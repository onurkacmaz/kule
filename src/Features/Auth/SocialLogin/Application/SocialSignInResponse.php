<?php

namespace Features\Auth\SocialLogin\Application;

use Features\Auth\Shared\Resources\UserResource;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The JSON answer for a social sign-in result, shared by the callback and
 * the link endpoints. Signed-in answers have the shape of a password login.
 */
final class SocialSignInResponse
{
    public static function make(SocialSignInResult $result, string $provider): JsonResponse
    {
        return match ($result->result) {
            SocialSignInResult::AUTHENTICATED => $result->user->toResource(UserResource::class)->additional([
                'status' => 'success',
                'message' => __('User logged in successfully'),
                'data' => [
                    'result' => $result->result,
                    'token' => $result->token,
                    'new_user' => $result->newUser,
                    'two_factor_required' => false,
                ],
            ])->response()->setStatusCode(Response::HTTP_OK),

            SocialSignInResult::TWO_FACTOR_REQUIRED => $result->user->toResource(UserResource::class)->additional([
                'status' => 'success',
                'message' => __('Two-factor authentication required. Please provide the code from your authenticator app.'),
                'data' => [
                    'result' => $result->result,
                    'token' => $result->token,
                    'two_factor_required' => true,
                ],
            ])->response()->setStatusCode(Response::HTTP_ACCEPTED),

            SocialSignInResult::LINK_REQUIRED => response()->json([
                'status' => 'success',
                'message' => __('An account with this e-mail address already exists. Confirm it is yours to link it.'),
                'data' => [
                    'result' => $result->result,
                    'ticket' => $result->token,
                    'email' => $result->user->email,
                    'provider' => $provider,
                    'methods' => $result->methods,
                ],
            ]),

            default => response()->json([
                'status' => 'success',
                'message' => __('The account was connected.'),
                'data' => ['result' => $result->result, 'provider' => $provider],
            ]),
        };
    }
}
