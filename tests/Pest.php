<?php

use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use Features\Acl\Shared\Support\SystemRoles;
use Features\Auth\Passkeys\Infrastructure\WebAuthnServer;
use Features\Auth\Shared\Infrastructure\Eloquent\Models\Passkey;
use Features\Auth\Shared\Notifications\EmailCodeNotification;
use Features\Auth\SocialLogin\Infrastructure\SocialProviders;
use Features\Auth\TwoFactorAuth\Infrastructure\Support\TwoFactor;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Support\FakeSocialProviders;
use Tests\Support\VirtualAuthenticator;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
 // ->use(Illuminate\Foundation\Testing\RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Attach a new user to an organization (created when none is given) with the
 * role of the given slug: the shared system role for "owner", "admin" and
 * "member", as in production, or an organization scoped role otherwise. An
 * "owner" of a new organization is also its owner (`owner_id`).
 *
 * @return array{0: User, 1: Organization, 2: Role}
 */
function userInOrganization(string $roleSlug = 'member', ?Organization $organization = null): array
{
    $user = User::factory()->create();
    $organization ??= Organization::factory()->create(
        $roleSlug === SystemRoles::OWNER ? ['owner_id' => $user->id] : []
    );

    $role = array_key_exists($roleSlug, SystemRoles::definitions())
        ? SystemRoles::ensure($roleSlug)
        : Role::query()->withoutOrganization()
            ->where('organization_id', $organization->id)
            ->where('slug', $roleSlug)
            ->first()
            ?? Role::factory()->create([
                'organization_id' => $organization->id,
                'slug' => $roleSlug,
                'name' => ucfirst($roleSlug),
            ]);

    $organization->users()->attach($user->id, ['role_id' => $role->id]);

    return [$user, $organization, $role];
}

/**
 * Switch the authenticated API identity inside a single test: forget the
 * resolved guards (Sanctum caches the user between requests) and send the
 * given bearer token, or none.
 */
function actingWithToken(?string $token)
{
    $test = test();
    app('auth')->forgetGuards();
    $test->flushHeaders();

    return $token === null ? $test : $test->withToken($token);
}

/**
 * A user (password "Password123!" unless overridden) and a real Sanctum token,
 * so per-token state such as identity confirmation can be tested.
 *
 * @return array{0: User, 1: string, 2: PersonalAccessToken}
 */
function userWithToken(array $attributes = []): array
{
    $user = User::factory()->create(['password' => Hash::make('Password123!'), ...$attributes]);
    $token = $user->createToken('test');

    return [$user, $token->plainTextToken, $token->accessToken];
}

function testTotpSecret(): string
{
    return 'JBSWY3DPEHPK3PXP';
}

function enableTotp(User $user): void
{
    $user->forceFill([
        'two_factor_enabled' => true,
        'two_factor_verified' => true,
        'two_factor_secret' => testTotpSecret(),
    ])->save();
}

function currentTotp(): string
{
    return app(TwoFactor::class)->generateOtp(testTotpSecret());
}

/**
 * The code of the last confirmation e-mail sent to the user (Notification::fake() required).
 */
function sentEmailCode(User $user): string
{
    $code = null;

    Notification::assertSentTo(
        $user,
        EmailCodeNotification::class,
        function ($notification) use (&$code) {
            $code = $notification->code;

            return true;
        }
    );

    return $code;
}

/**
 * Confirm the identity of the token's user with their password (see userWithToken()).
 */
function confirmIdentity(string $token, string $password = 'Password123!'): void
{
    // Requests in one test share the resolved guard; confirm for this token's user.
    app('auth')->forgetGuards();

    test()->withToken($token)->postJson('/api/v1/auth/confirm', ['password' => $password])->assertOk();
}

function oauthTestCallback(string $provider = 'google'): string
{
    return "https://app.test/api/auth/oauth/{$provider}/callback";
}

/**
 * Replace Google and GitHub by a fake and allow the test callbacks.
 */
function fakeSocialProviders(): FakeSocialProviders
{
    config(['social.redirect_uris' => [oauthTestCallback('google'), oauthTestCallback('github')]]);
    $providers = new FakeSocialProviders;
    app()->instance(SocialProviders::class, $providers);

    return $providers;
}

/**
 * Start an OAuth flow and come back with a code, as the frontend does.
 */
function oauthCallback(string $provider = 'google', string $intent = 'login', ?string $token = null): TestResponse
{
    $redirectUri = oauthTestCallback($provider);
    $request = $token ? test()->withToken($token) : test();
    $state = $request->postJson("/api/v1/auth/oauth/{$provider}/redirect", ['redirect_uri' => $redirectUri, 'intent' => $intent])
        ->assertOk()
        ->json('data.state');

    // A connect finishes for the signed-in user who started it; a sign-in carries no token.
    app('auth')->forgetGuards();

    return test()->withHeaders(['Authorization' => $token ? "Bearer {$token}" : ''])->postJson("/api/v1/auth/oauth/{$provider}/callback", [
        'code' => 'the-code',
        'state' => $state,
        'redirect_uri' => $redirectUri,
    ]);
}

/**
 * Register a software passkey for the user, as the browser would.
 *
 * @return array{0: Passkey, 1: VirtualAuthenticator}
 */
function registerPasskey(User $user, ?VirtualAuthenticator $authenticator = null): array
{
    $authenticator ??= new VirtualAuthenticator;
    $server = app(WebAuthnServer::class);
    $challenge = random_bytes(32);

    $verified = $server->verifyAttestation($authenticator->register($server->creationOptions($user, $challenge)), $challenge, $user);

    $passkey = new Passkey;
    $passkey->forceFill([...$verified, 'user_id' => $user->id, 'name' => 'Test passkey'])->save();

    return [$passkey, $authenticator];
}

/**
 * Ask for sign-in options and answer them with the authenticator.
 *
 * @return array{challenge_id: string, credential: array<string, mixed>}
 */
function passkeyAssertion(VirtualAuthenticator $authenticator, ?string $token = null, bool $userVerified = true, ?string $origin = null): array
{
    $request = $token ? test()->withToken($token) : test();
    $data = $request->postJson('/api/v1/auth/passkeys/assertion-options')->assertOk()->json('data');

    return [
        'challenge_id' => $data['challenge_id'],
        'credential' => $authenticator->assert($data['options']['challenge'], $userVerified, $origin),
    ];
}
