<?php

namespace Features\Auth\SignInMethods\Application;

use App\Models\User;
use Dedoc\Scramble\Attributes\Group;
use Features\Audit\Infrastructure\Support\AuditLogger;
use Features\Auth\Shared\Infrastructure\Eloquent\Models\SocialIdentity;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

#[Group('Authentication')]
class DisconnectProviderController
{
    /**
     * Disconnect Google or GitHub from the signed-in user.
     *
     * Refused when it is the account's last way to sign in.
     *
     * @throws ValidationException
     */
    public function __invoke(Request $request, string $provider, AuditLogger $audit): Response
    {
        /** @var User $user */
        $user = $request->user();

        DB::transaction(function () use ($user, $provider, $audit) {
            // Count on the locked row, so two removals cannot both pass the last-method check.
            /** @var User $locked */
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            /** @var SocialIdentity $identity */
            $identity = $locked->socialIdentities()->where('provider', $provider)->firstOrFail();

            if ($locked->signInMethodCount() <= 1) {
                throw ValidationException::withMessages([
                    'provider' => [__('This is your last way to sign in. Add another one before removing it.')],
                ]);
            }

            $identity->delete();
            $audit->action('auth.social.unlinked', $locked, ['provider' => $provider]);
        });

        return response()->noContent();
    }
}
