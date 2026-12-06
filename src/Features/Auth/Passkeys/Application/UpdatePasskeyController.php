<?php

namespace Features\Auth\Passkeys\Application;

use App\Models\User;
use Dedoc\Scramble\Attributes\Group;
use Features\Auth\Shared\Infrastructure\Eloquent\Models\Passkey;
use Features\Auth\Shared\Resources\PasskeyResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Authentication')]
class UpdatePasskeyController
{
    /**
     * Rename one of the signed-in user's passkeys.
     */
    public function __invoke(Request $request, string $passkey): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
        ]);

        /** @var User $user */
        $user = $request->user();
        /** @var Passkey $model */
        $model = $user->passkeys()->findOrFail($passkey);
        $model->update(['name' => $validated['name']]);

        return $model->toResource(PasskeyResource::class)->additional([
            'status' => 'success',
            'message' => __('The passkey was renamed.'),
        ])->response();
    }
}
