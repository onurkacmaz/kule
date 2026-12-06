<?php

namespace Features\Auth\SocialLogin\Application;

use Exception;
use Illuminate\Http\JsonResponse;
use Infrastructure\Http\ApiError;

class InvalidLinkTicketException extends Exception
{
    public function render(): JsonResponse
    {
        return ApiError::make('This link request has expired. Please sign in again.', 401);
    }
}
