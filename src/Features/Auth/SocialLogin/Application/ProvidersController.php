<?php

namespace Features\Auth\SocialLogin\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Auth\SocialLogin\Infrastructure\SocialProviders;
use Illuminate\Http\JsonResponse;

#[Group('Authentication')]
class ProvidersController
{
    /**
     * List the social sign-in providers that are enabled.
     */
    public function __invoke(SocialProviders $providers): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => ['providers' => $providers->enabled()],
        ]);
    }
}
