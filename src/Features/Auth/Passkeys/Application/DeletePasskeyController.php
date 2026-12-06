<?php

namespace Features\Auth\Passkeys\Application;

use App\Models\User;
use Dedoc\Scramble\Attributes\Group;
use Features\Audit\Infrastructure\Support\AuditLogger;
use Features\Auth\Shared\Infrastructure\Eloquent\Models\Passkey;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

#[Group('Authentication')]
class DeletePasskeyController
{
    /**
     * Remove one of the signed-in user's passkeys.
     *
     * Refused when it is the account's last way to sign in.
     *
     * @throws ValidationException
     */
    public function __invoke(Request $request, string $passkey, AuditLogger $audit): Response
    {
        /** @var User $user */
        $user = $request->user();

        DB::transaction(function () use ($user, $passkey, $audit) {
            // Count on the locked row, so two removals cannot both pass the last-method check.
            /** @var User $locked */
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            /** @var Passkey $model */
            $model = $locked->passkeys()->findOrFail($passkey);

            if ($locked->signInMethodCount() <= 1) {
                throw ValidationException::withMessages([
                    'passkey' => [__('This is your last way to sign in. Add another one before removing it.')],
                ]);
            }

            $model->delete();
            $audit->action('auth.passkey.removed', $model, ['name' => $model->name]);
        });

        return response()->noContent();
    }
}
