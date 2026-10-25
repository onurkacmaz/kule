<?php

namespace Features\StatusPage\UnlockStatusPage\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\StatusPage\Shared\Support\PublicStatusPageAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Infrastructure\Http\ApiError;

#[Group('Status Pages')]
class UnlockStatusPageController
{
    /**
     * Unlock a password-protected status page.
     *
     * Answers the token to send in `X-Status-Page-Token`; it stays valid
     * until the password changes. 10 attempts per minute.
     *
     * @unauthenticated
     */
    public function __invoke(Request $request, string $slug): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string', 'max:100']]);
        $page = PublicStatusPageAccess::bySlug($slug);

        if (! $page->isPrivate()) {
            return response()->json(['status' => 'success', 'data' => ['token' => null]]);
        }

        if (! Hash::check($data['password'], (string) $page->password)) {
            return ApiError::make('The password is not correct.', 422, ['errors' => ['password' => [__('The password is not correct.')]]]);
        }

        return response()->json([
            'status' => 'success',
            'message' => __('Status page unlocked'),
            'data' => ['token' => $page->accessToken()],
        ]);
    }
}
