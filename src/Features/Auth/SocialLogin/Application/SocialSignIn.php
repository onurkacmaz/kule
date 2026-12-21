<?php

namespace Features\Auth\SocialLogin\Application;

use App\Models\User;
use Features\Audit\Infrastructure\Support\AuditLogger;
use Features\Auth\Login\Application\LoginUserHandler;
use Features\Auth\Login\Events\LoginSucceeded;
use Features\Auth\Register\Application\RegistrationPolicy;
use Features\Auth\Register\Events\UserRegisterSucceeded;
use Features\Auth\Shared\Infrastructure\Eloquent\Models\SocialIdentity;
use Features\Auth\Shared\Notifications\SignInMethodAddedNotification;
use Features\Auth\Shared\Support\IdentityProof;
use Features\Auth\Shared\Support\RevokeSignInMethods;
use Features\Auth\SocialLogin\Infrastructure\ProviderUser;
use Features\Auth\SocialLogin\Infrastructure\SocialProviders;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Decides what a social sign-in does. Every rule about which account a
 * Google or GitHub identity may reach lives here:
 *
 * - an address the provider did not verify is refused;
 * - an identity already linked signs in its user (matched on the provider's
 *   user id, never on the e-mail);
 * - an unknown address creates an account without a password;
 * - an address an account already uses is linked after a proof, or handed
 *   over when that account never proved it (see existingAccount());
 * - `connect` links the identity to the signed-in user who started the flow.
 */
class SocialSignIn
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly IdentityProof $proofs,
        private readonly RevokeSignInMethods $revoke,
    ) {}

    /**
     * @param  array{provider: string, redirect_uri: string, intent: string, user_id: ?string, verifier: string}  $state
     *
     * @throws ValidationException
     */
    public function handle(ProviderUser $account, array $state): SocialSignInResult
    {
        return $this->refuseRaces($account, fn () => $this->decide($account, $state));
    }

    /**
     * @param  array{provider: string, redirect_uri: string, intent: string, user_id: ?string, verifier: string}  $state
     *
     * @throws ValidationException
     */
    private function decide(ProviderUser $account, array $state): SocialSignInResult
    {
        if (! $account->emailVerified) {
            throw ValidationException::withMessages([
                'email' => [__('Your :provider e-mail address is not verified. Verify it there, then try again.', ['provider' => SocialProviders::label($account->provider)])],
            ]);
        }

        if ($state['intent'] === 'connect') {
            return $this->connect($account, $state['user_id']);
        }

        $identity = $this->identity($account);

        if ($identity !== null) {
            // The identity of a deleted account signs nobody in.
            if ($identity->user === null) {
                throw ValidationException::withMessages([
                    'email' => [__('This e-mail address belongs to a deleted account.')],
                ]);
            }

            return $this->signIn($identity->user, $account->provider);
        }

        $existing = User::query()->withTrashed()->where('email', $account->email)->first();

        if ($existing !== null) {
            return $this->existingAccount($existing, $account);
        }

        if (! RegistrationPolicy::allows($account->email)) {
            throw ValidationException::withMessages(['email' => [RegistrationPolicy::refusal()]]);
        }

        return $this->signIn($this->signUp($account), $account->provider, newUser: true);
    }

    /**
     * An account already uses the provider's address.
     *
     * - Its address was proven at least once (`email_first_verified_at`): the
     *   person must prove the account is theirs before the identity is linked
     *   (a mistyped new address must never hand over an account).
     * - It was never proven: the provider's verified owner of the address gets
     *   it, and whatever anyone set up on it before is removed.
     *
     * @throws ValidationException
     */
    protected function existingAccount(User $user, ProviderUser $account): SocialSignInResult
    {
        if ($user->trashed()) {
            throw ValidationException::withMessages([
                'email' => [__('This e-mail address belongs to a deleted account.')],
            ]);
        }

        if ($user->email_first_verified_at === null) {
            return $this->signIn($this->takeOver($user, $account), $account->provider);
        }

        // One identity per provider: a second account of the same provider is
        // refused now, not after the person has proved the account.
        if ($user->socialIdentities()->where('provider', $account->provider)->exists()) {
            throw ValidationException::withMessages([
                'provider' => [__('Your account is already connected to :provider. Disconnect it first.', ['provider' => SocialProviders::label($account->provider)])],
            ]);
        }

        $methods = array_values(array_diff($this->proofs->methods($user), LinkAccountController::refusedProofs($user)));

        return SocialSignInResult::linkRequired($user, LinkTicket::issue($user, $account), $methods);
    }

    /**
     * Hand a never-verified account to the provider's verified owner of its
     * address. All or nothing, under a lock on the user's row: a failure
     * halfway must not leave an account stripped of its sign-in methods, and
     * two concurrent takeovers must not both run.
     *
     * @throws ValidationException
     */
    private function takeOver(User $user, ProviderUser $account): User
    {
        return DB::transaction(function () use ($user, $account) {
            /** @var User|null $locked */
            $locked = User::query()->lockForUpdate()->find($user->getKey());

            if ($locked === null || $locked->email_first_verified_at !== null) {
                throw ValidationException::withMessages(['state' => [__('This sign-in has expired. Please start again.')]]);
            }

            $this->revoke->forTakeover($locked, $account->provider);
            $locked->refresh()->markEmailAsVerified();
            $this->link($locked, $account);

            return $locked;
        });
    }

    /**
     * A concurrent request created the same account or identity between our
     * check and our insert: answer like the check would have, not with a 500.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     *
     * @throws ValidationException
     */
    private function refuseRaces(ProviderUser $account, callable $work): mixed
    {
        try {
            return $work();
        } catch (UniqueConstraintViolationException $e) {
            report($e);

            throw ValidationException::withMessages([
                'provider' => [__('This :provider account was just linked by another request. Please try again.', ['provider' => SocialProviders::label($account->provider)])],
            ]);
        }
    }

    /**
     * Link after the person proved the account is theirs. A passkey proof is a
     * complete sign-in on its own; any other proof still goes through 2FA.
     *
     * @throws ValidationException
     */
    public function linkConfirmed(User $user, ProviderUser $account, bool $byPasskey): SocialSignInResult
    {
        return $this->refuseRaces($account, fn () => $this->linkAfterProof($user, $account, $byPasskey));
    }

    /**
     * @throws ValidationException
     */
    private function linkAfterProof(User $user, ProviderUser $account, bool $byPasskey): SocialSignInResult
    {
        $identity = $this->identity($account);

        if ($identity !== null && $identity->user_id !== $user->id) {
            throw ValidationException::withMessages([
                'provider' => [__('This :provider account is already linked to another user.', ['provider' => SocialProviders::label($account->provider)])],
            ]);
        }

        if ($identity === null && $user->socialIdentities()->where('provider', $account->provider)->exists()) {
            throw ValidationException::withMessages([
                'provider' => [__('Your account is already connected to :provider. Disconnect it first.', ['provider' => SocialProviders::label($account->provider)])],
            ]);
        }

        if ($identity === null) {
            $this->link($user, $account);
        }

        // The provider vouched for its address, and the person proved the
        // account: that verifies the account's address only if it still is
        // the provider's (it may have changed since the ticket was issued).
        if (! $user->hasVerifiedEmail() && strcasecmp($user->email, $account->email) === 0) {
            $user->markEmailAsVerified();
        }

        return $this->signIn($user, $account->provider, skipTwoFactor: $byPasskey);
    }

    public function signIn(User $user, string $provider, bool $newUser = false, bool $skipTwoFactor = false): SocialSignInResult
    {
        if (! $skipTwoFactor && $user->hasTwoFactorEnabled()) {
            return SocialSignInResult::twoFactorRequired($user, $user->createJwtToken());
        }

        $token = LoginUserHandler::issueToken($user);

        LoginSucceeded::dispatch('social:'.$provider, $user, false);

        return SocialSignInResult::authenticated($user, $token, $newUser);
    }

    public function link(User $user, ProviderUser $account): SocialIdentity
    {
        /** @var SocialIdentity $identity */
        $identity = $user->socialIdentities()->create([
            'provider' => $account->provider,
            'provider_user_id' => $account->id,
            'email' => $account->email,
        ]);

        $user->notify(new SignInMethodAddedNotification(SocialProviders::label($account->provider)));

        $this->audit->action('auth.social.linked', $user, ['provider' => $account->provider]);

        return $identity;
    }

    private function identity(ProviderUser $account): ?SocialIdentity
    {
        return SocialIdentity::query()
            ->with('user')
            ->where('provider', $account->provider)
            ->where('provider_user_id', $account->id)
            ->first();
    }

    /**
     * @throws ValidationException
     */
    private function connect(ProviderUser $account, ?string $userId): SocialSignInResult
    {
        $user = $userId ? User::query()->find($userId) : null;

        if ($user === null) {
            throw ValidationException::withMessages(['state' => [__('This sign-in has expired. Please start again.')]]);
        }

        $identity = $this->identity($account);

        if ($identity !== null && $identity->user_id !== $user->id) {
            throw ValidationException::withMessages([
                'provider' => [__('This :provider account is already linked to another user.', ['provider' => SocialProviders::label($account->provider)])],
            ]);
        }

        if ($identity === null && $user->socialIdentities()->where('provider', $account->provider)->exists()) {
            throw ValidationException::withMessages([
                'provider' => [__('Your account is already connected to :provider. Disconnect it first.', ['provider' => SocialProviders::label($account->provider)])],
            ]);
        }

        if ($identity === null) {
            $this->link($user, $account);
        }

        return SocialSignInResult::connected($user);
    }

    private function signUp(ProviderUser $account): User
    {
        return DB::transaction(function () use ($account) {
            $user = new User;
            $user->forceFill([
                'name' => $account->name,
                'email' => $account->email,
                'password' => null,
                'locale' => app()->getLocale(),
                'email_verified_at' => now(),
                'email_first_verified_at' => now(),
            ])->save();

            $user->assignDefaultRole();

            $user->socialIdentities()->create([
                'provider' => $account->provider,
                'provider_user_id' => $account->id,
                'email' => $account->email,
            ]);

            $this->audit->action('auth.social.signed_up', $user, ['provider' => $account->provider]);

            UserRegisterSucceeded::dispatch($user);

            return $user->refresh();
        });
    }
}
