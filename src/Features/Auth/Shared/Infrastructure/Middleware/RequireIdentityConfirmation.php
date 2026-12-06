<?php

namespace Features\Auth\Shared\Infrastructure\Middleware;

use Closure;
use Features\Auth\Shared\Support\IdentityConfirmation;
use Illuminate\Http\Request;
use Infrastructure\Http\ApiError;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware `identity.confirmed`: the request's API token must have
 * been confirmed recently (POST /api/v1/auth/confirm). Answers 423 with
 * `data.confirmation_required` so a client can ask for a proof and retry.
 */
class RequireIdentityConfirmation
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! IdentityConfirmation::isConfirmed($request->user()?->currentAccessToken())) {
            return ApiError::make('Confirm your identity to continue.', 423, [
                'data' => ['confirmation_required' => true],
            ]);
        }

        return $next($request);
    }
}
