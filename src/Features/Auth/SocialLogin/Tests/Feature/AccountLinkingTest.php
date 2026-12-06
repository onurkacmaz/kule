<?php

use App\Models\Organization;
use App\Models\User;
use Features\Acl\Shared\Support\SystemRoles;
use Features\Audit\Infrastructure\Eloquent\Models\AuditLog;
use Features\Auth\Shared\Infrastructure\Eloquent\Models\Passkey;
use Features\Auth\Shared\Infrastructure\Eloquent\Models\SocialIdentity;
use Features\Auth\Shared\Notifications\SignInMethodAddedNotification;
use Features\Auth\Shared\Support\EmailCode;
use Features\Auth\SocialLogin\Application\LinkAccountController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->providers = fakeSocialProviders();
});

function existingUser(array $attributes = []): User
{
    return User::factory()->create([
        'email' => 'ayse@example.com',
        'password' => Hash::make('Password123!'),
        ...$attributes,
    ]);
}

function linkTicket(): string
{
    return oauthCallback()
        ->assertOk()
        ->assertJsonPath('data.result', 'link_required')
        ->json('data.ticket');
}

it('asks to confirm an existing verified account before linking', function (): void {
    existingUser();
    $this->providers->willReturn('google', 'g-1', 'ayse@example.com');

    oauthCallback()
        ->assertOk()
        ->assertJsonPath('data.result', 'link_required')
        ->assertJsonPath('data.email', 'ayse@example.com')
        ->assertJsonPath('data.provider', 'google')
        ->assertJsonPath('data.methods', ['password', 'email_code'])
        ->assertJsonMissingPath('data.token');

    expect(SocialIdentity::query()->count())->toBe(0);
});

it('does not offer TOTP alone as a proof for linking', function (): void {
    $user = existingUser();
    enableTotp($user);
    $this->providers->willReturn('google', 'g-1', 'ayse@example.com');

    oauthCallback()->assertJsonPath('data.methods', ['password', 'email_code']);
});

it('links with the password and signs in', function (): void {
    Notification::fake();
    $user = existingUser();
    $this->providers->willReturn('google', 'g-1', 'ayse@example.com');

    $this->postJson('/api/v1/auth/oauth/link', ['ticket' => linkTicket(), 'password' => 'Password123!'])
        ->assertOk()
        ->assertJsonPath('data.result', 'authenticated')
        ->assertJsonPath('data.id', $user->id);

    expect($user->socialIdentities()->sole()->provider_user_id)->toBe('g-1')
        ->and(Hash::check('Password123!', $user->fresh()->password))->toBeTrue();
    Notification::assertSentTo($user, SignInMethodAddedNotification::class);
    expect(AuditLog::query()->where('event', 'auth.social.linked')->exists())->toBeTrue();
});

it('does not link with a wrong password', function (): void {
    existingUser();
    $this->providers->willReturn('google', 'g-1', 'ayse@example.com');

    $this->postJson('/api/v1/auth/oauth/link', ['ticket' => linkTicket(), 'password' => 'wrong'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('proof');

    expect(SocialIdentity::query()->count())->toBe(0);
});

it('accepts a ticket only once', function (): void {
    existingUser();
    $this->providers->willReturn('google', 'g-1', 'ayse@example.com');
    $ticket = linkTicket();

    $this->postJson('/api/v1/auth/oauth/link', ['ticket' => $ticket, 'password' => 'Password123!'])->assertOk();
    $this->postJson('/api/v1/auth/oauth/link', ['ticket' => $ticket, 'password' => 'Password123!'])->assertUnauthorized();
});

it('does not take a two-factor challenge as a link ticket', function (): void {
    $user = existingUser();

    $this->postJson('/api/v1/auth/oauth/link', ['ticket' => $user->createJwtToken(), 'password' => 'Password123!'])
        ->assertUnauthorized();
});

it('does not take a link ticket as a two-factor challenge', function (): void {
    $user = existingUser();
    enableTotp($user);
    $this->providers->willReturn('google', 'g-1', 'ayse@example.com');

    $this->postJson('/api/v1/2fa/challenge', ['jwt' => linkTicket(), 'code' => currentTotp()])->assertUnauthorized();
});

it('refuses an expired ticket', function (): void {
    existingUser();
    $this->providers->willReturn('google', 'g-1', 'ayse@example.com');
    $ticket = linkTicket();

    $this->travel(11)->minutes();

    $this->postJson('/api/v1/auth/oauth/link', ['ticket' => $ticket, 'password' => 'Password123!'])->assertUnauthorized();
});

it('links with a code sent by e-mail', function (): void {
    Notification::fake();
    $user = existingUser(['password' => null]);
    SocialIdentity::factory()->for($user)->create(['provider' => 'github', 'provider_user_id' => '42']);
    $this->providers->willReturn('google', 'g-1', 'ayse@example.com');
    $ticket = linkTicket();

    $this->postJson('/api/v1/auth/oauth/link/email-code', ['ticket' => $ticket])->assertAccepted();
    $this->postJson('/api/v1/auth/oauth/link', ['ticket' => $ticket, 'email_code' => sentEmailCode($user)])
        ->assertOk()
        ->assertJsonPath('data.result', 'authenticated');

    expect($user->socialIdentities()->pluck('provider')->sort()->values()->all())->toBe(['github', 'google']);
});

it('still asks a user with 2FA for a code after the password', function (): void {
    $user = existingUser();
    enableTotp($user);
    $this->providers->willReturn('google', 'g-1', 'ayse@example.com');

    $jwt = $this->postJson('/api/v1/auth/oauth/link', ['ticket' => linkTicket(), 'password' => 'Password123!'])
        ->assertStatus(202)
        ->assertJsonPath('data.result', 'two_factor_required')
        ->json('data.token');

    $this->postJson('/api/v1/2fa/challenge', ['jwt' => $jwt, 'code' => currentTotp()])->assertOk();
    expect($user->socialIdentities()->count())->toBe(1);
});

it('never hands over an account whose address was verified before and has just changed', function (): void {
    $user = existingUser(['email_verified_at' => null, 'email_first_verified_at' => now()->subYear()]);
    $this->providers->willReturn('google', 'g-1', 'ayse@example.com');

    oauthCallback()->assertOk()->assertJsonPath('data.result', 'link_required');

    expect(Hash::check('Password123!', $user->fresh()->password))->toBeTrue()
        ->and($user->socialIdentities()->count())->toBe(0);
});

it('hands a never-verified account to the provider’s verified owner and removes everything else', function (): void {
    $user = existingUser(['email_verified_at' => null, 'email_first_verified_at' => null]);
    enableTotp($user);
    Passkey::factory()->for($user)->create();
    SocialIdentity::factory()->for($user)->create(['provider' => 'github', 'provider_user_id' => 'attacker']);
    $user->createToken('attacker-1');
    $user->createToken('attacker-2');
    $organization = Organization::factory()->create(['owner_id' => $user->id]);
    $organization->users()->attach($user->id, ['role_id' => SystemRoles::ensure('owner')->id]);
    $this->providers->willReturn('google', 'g-1', 'ayse@example.com');

    oauthCallback()
        ->assertOk()
        ->assertJsonPath('data.result', 'authenticated')
        ->assertJsonPath('data.id', $user->id);

    $user->refresh();
    expect($user->hasPassword())->toBeFalse()
        ->and($user->tokens()->count())->toBe(1)
        ->and($user->hasTwoFactorEnabled())->toBeFalse()
        ->and($user->two_factor_secret)->toBeNull()
        ->and($user->two_factor_recovery_codes)->toBeNull()
        ->and($user->passkeys()->count())->toBe(0)
        ->and($user->socialIdentities()->pluck('provider')->all())->toBe(['google'])
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->email_first_verified_at)->not->toBeNull()
        ->and($user->organizations()->count())->toBe(1);
    expect(AuditLog::query()->where('event', 'auth.social.takeover')->exists())->toBeTrue();
});

it('refuses an address that belongs to a deleted account', function (): void {
    existingUser()->delete();
    $this->providers->willReturn('google', 'g-1', 'ayse@example.com');

    oauthCallback()->assertUnprocessable()->assertJsonValidationErrors('email');
});

it('does not take an e-mailed code while the account’s address is not verified', function (): void {
    Notification::fake();
    $user = existingUser(['email_verified_at' => null, 'email_first_verified_at' => now()->subYear()]);
    $this->providers->willReturn('google', 'g-1', 'ayse@example.com');

    $ticket = oauthCallback()
        ->assertJsonPath('data.result', 'link_required')
        ->assertJsonPath('data.methods', ['password'])
        ->json('data.ticket');

    $this->postJson('/api/v1/auth/oauth/link/email-code', ['ticket' => $ticket])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('ticket');

    // Even a valid code (sent some other way) is not a proof for this address.
    EmailCode::send($user, LinkAccountController::EMAIL_CODE_PURPOSE);
    $this->postJson('/api/v1/auth/oauth/link', ['ticket' => $ticket, 'email_code' => sentEmailCode($user)])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('proof');

    expect($user->socialIdentities()->count())->toBe(0);
});

it('keeps the provider e-mail and name out of the link ticket', function (): void {
    existingUser();
    $this->providers->willReturn('google', 'g-1', 'ayse@example.com', name: 'Ayşe Demir');

    $payload = json_decode(base64_decode(strtr(explode('.', linkTicket())[1], '-_', '+/')), true);

    expect($payload)->not->toHaveKeys(['provider_email', 'provider_name'])
        ->and(json_encode($payload))->not->toContain('ayse@example.com');
});

it('does not mark a changed address verified when linking', function (): void {
    $user = existingUser(['email_verified_at' => null]);
    $this->providers->willReturn('google', 'g-1', 'ayse@example.com');
    $ticket = linkTicket();

    // The address changes while the person is on the linking page.
    $user->forceFill(['email' => 'other@example.com', 'email_verified_at' => null])->save();

    $this->postJson('/api/v1/auth/oauth/link', ['ticket' => $ticket, 'password' => 'Password123!'])->assertOk();

    expect($user->fresh()->email_verified_at)->toBeNull();
});

it('refuses a second account of a provider before asking for a proof', function (): void {
    $user = existingUser();
    $user->socialIdentities()->create(['provider' => 'google', 'provider_user_id' => 'g-old', 'email' => 'ayse@example.com']);
    $this->providers->willReturn('google', 'g-new', 'ayse@example.com');

    oauthCallback()
        ->assertUnprocessable()
        ->assertJsonValidationErrors('provider');
});

it('refuses an identity whose account was deleted', function (): void {
    $user = existingUser();
    $user->socialIdentities()->create(['provider' => 'google', 'provider_user_id' => 'g-1', 'email' => 'ayse@example.com']);
    $user->delete();
    $this->providers->willReturn('google', 'g-1', 'ayse@example.com');

    oauthCallback()
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email');
});

it('answers 422 when a concurrent request linked the same identity first', function (): void {
    $user = existingUser();
    $this->providers->willReturn('google', 'g-1', 'ayse@example.com');
    $ticket = linkTicket();
    $other = User::factory()->create();

    // Another request links the same provider account between the check and the insert.
    SocialIdentity::creating(function (SocialIdentity $identity) use ($other): void {
        SocialIdentity::withoutEvents(fn () => (new SocialIdentity)->forceFill([
            'user_id' => $other->id, 'provider' => 'google', 'provider_user_id' => 'g-1', 'email' => 'x@example.com',
        ])->save());
    });

    $this->postJson('/api/v1/auth/oauth/link', ['ticket' => $ticket, 'password' => 'Password123!'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('provider');
});

it('rolls the takeover back when linking fails', function (): void {
    $user = existingUser(['email_verified_at' => null, 'email_first_verified_at' => null]);
    $this->providers->willReturn('google', 'g-1', 'ayse@example.com');

    SocialIdentity::creating(fn () => throw new RuntimeException('database went away'));

    $this->withoutExceptionHandling();
    expect(fn () => oauthCallback())->toThrow(RuntimeException::class);

    expect($user->fresh()->password)->not->toBeNull()
        ->and($user->fresh()->email_verified_at)->toBeNull();
});
