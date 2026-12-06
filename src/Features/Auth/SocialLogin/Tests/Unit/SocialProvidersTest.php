<?php

use Features\Auth\SocialLogin\Infrastructure\PkceState;
use Features\Auth\SocialLogin\Infrastructure\SocialProviderException;
use Features\Auth\SocialLogin\Infrastructure\SocialProviders;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    config([
        'social.providers.google' => ['client_id' => 'google-id', 'client_secret' => 'google-secret'],
        'social.providers.github' => ['client_id' => 'github-id', 'client_secret' => 'github-secret'],
    ]);
});

function queryOf(string $url): array
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return $query;
}

it('lists only providers with credentials', function (): void {
    config(['social.providers.github.client_secret' => '']);

    expect(app(SocialProviders::class)->enabled())->toBe(['google'])
        ->and(app(SocialProviders::class)->isEnabled('github'))->toBeFalse()
        ->and(app(SocialProviders::class)->isEnabled('gitlab'))->toBeFalse();
});

it('builds the google authorize url with state, scopes and PKCE', function (): void {
    $url = app(SocialProviders::class)->authorizeUrl('google', 'https://app.test/cb', 'the-state', 'the-challenge');
    $query = queryOf($url);

    expect($url)->toStartWith('https://accounts.google.com/o/oauth2/v2/auth?')
        ->and($query)->toMatchArray([
            'client_id' => 'google-id',
            'redirect_uri' => 'https://app.test/cb',
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => 'the-state',
            'code_challenge' => 'the-challenge',
            'code_challenge_method' => 'S256',
        ]);
});

it('builds the github authorize url with state, scopes and PKCE', function (): void {
    $query = queryOf(app(SocialProviders::class)->authorizeUrl('github', 'https://app.test/cb', 's', 'c'));

    expect($query)->toMatchArray([
        'client_id' => 'github-id',
        'scope' => 'read:user user:email',
        'state' => 's',
        'code_challenge' => 'c',
        'code_challenge_method' => 'S256',
    ]);
});

it('exchanges a google code with the PKCE verifier and reads the verified e-mail', function (): void {
    Http::fake([
        'oauth2.googleapis.com/token' => Http::response(['access_token' => 'g-token']),
        'openidconnect.googleapis.com/v1/userinfo' => Http::response([
            'sub' => '1234567890', 'email' => 'Ayse@Example.com', 'email_verified' => true, 'name' => 'Ayşe',
        ]),
    ]);

    $user = app(SocialProviders::class)->userFromCode('google', 'the-code', 'https://app.test/cb', 'the-verifier');

    expect($user->provider)->toBe('google')
        ->and($user->id)->toBe('1234567890')
        ->and($user->email)->toBe('ayse@example.com')
        ->and($user->emailVerified)->toBeTrue()
        ->and($user->name)->toBe('Ayşe');

    Http::assertSent(fn (Request $request) => $request->url() === 'https://oauth2.googleapis.com/token'
        && $request['code'] === 'the-code'
        && $request['code_verifier'] === 'the-verifier'
        && $request['redirect_uri'] === 'https://app.test/cb'
        && $request['client_secret'] === 'google-secret');
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'userinfo')
        && $request->hasHeader('Authorization', 'Bearer g-token'));
});

it('marks an unverified google e-mail', function (): void {
    Http::fake([
        'oauth2.googleapis.com/token' => Http::response(['access_token' => 'g-token']),
        'openidconnect.googleapis.com/*' => Http::response(['sub' => '1', 'email' => 'a@example.com', 'email_verified' => false, 'name' => 'A']),
    ]);

    expect(app(SocialProviders::class)->userFromCode('google', 'c', 'https://app.test/cb', 'v')->emailVerified)->toBeFalse();
});

it('takes the primary verified github address', function (): void {
    Http::fake([
        'github.com/login/oauth/access_token' => Http::response(['access_token' => 'gh-token']),
        'api.github.com/user/emails' => Http::response([
            ['email' => 'old@example.com', 'primary' => false, 'verified' => true],
            ['email' => 'Main@Example.com', 'primary' => true, 'verified' => true],
        ]),
        'api.github.com/user' => Http::response(['id' => 42, 'login' => 'ayse', 'name' => null, 'email' => 'public@example.com']),
    ]);

    $user = app(SocialProviders::class)->userFromCode('github', 'the-code', 'https://app.test/cb', 'the-verifier');

    expect($user->id)->toBe('42')
        ->and($user->email)->toBe('main@example.com')
        ->and($user->emailVerified)->toBeTrue()
        ->and($user->name)->toBe('ayse');

    Http::assertSent(fn (Request $request) => $request->url() === 'https://github.com/login/oauth/access_token'
        && $request['code_verifier'] === 'the-verifier');
});

it('treats a github account whose primary address is unverified as unverified', function (): void {
    Http::fake([
        'github.com/login/oauth/access_token' => Http::response(['access_token' => 'gh-token']),
        'api.github.com/user/emails' => Http::response([
            ['email' => 'primary@example.com', 'primary' => true, 'verified' => false],
            ['email' => 'other@example.com', 'primary' => false, 'verified' => true],
        ]),
        'api.github.com/user' => Http::response(['id' => 42, 'login' => 'ayse', 'name' => 'Ayşe']),
    ]);

    $user = app(SocialProviders::class)->userFromCode('github', 'c', 'https://app.test/cb', 'v');

    expect($user->emailVerified)->toBeFalse()
        ->and($user->email)->toBe('primary@example.com');
});

it('fails when the provider refuses the code', function (): void {
    Http::fake(['github.com/login/oauth/access_token' => Http::response(['error' => 'bad_verification_code'])]);

    app(SocialProviders::class)->userFromCode('github', 'c', 'https://app.test/cb', 'v');
})->throws(SocialProviderException::class);

it('issues single-use state with a S256 challenge of its verifier', function (): void {
    $issued = PkceState::issue('google', 'https://app.test/cb', 'login', null);

    $stored = PkceState::pull($issued['state']);
    $expectedChallenge = rtrim(strtr(base64_encode(hash('sha256', $stored['verifier'], true)), '+/', '-_'), '=');

    expect($issued['challenge'])->toBe($expectedChallenge)
        ->and($stored)->toMatchArray(['provider' => 'google', 'redirect_uri' => 'https://app.test/cb', 'intent' => 'login', 'user_id' => null])
        ->and(strlen($stored['verifier']))->toBeGreaterThanOrEqual(43)
        ->and(PkceState::pull($issued['state']))->toBeNull();
});

it('forgets state after ten minutes', function (): void {
    $issued = PkceState::issue('github', 'https://app.test/cb', 'login', null);

    $this->travel(11)->minutes();

    expect(PkceState::pull($issued['state']))->toBeNull();
});
