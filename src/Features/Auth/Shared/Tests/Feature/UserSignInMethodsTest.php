<?php

use App\Models\User;
use Features\Auth\Shared\Infrastructure\Eloquent\Models\Passkey;
use Features\Auth\Shared\Infrastructure\Eloquent\Models\SocialIdentity;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('backfills email_first_verified_at from email_verified_at', function (): void {
    $migration = require database_path('migrations/2026_12_06_000001_add_sign_in_methods_to_users_table.php');
    $verifiedAt = now()->subDays(3)->startOfSecond();
    $user = User::factory()->create(['email_verified_at' => $verifiedAt]);

    $migration->down();
    $migration->up();

    $stored = DB::table('users')->where('id', $user->id)->value('email_first_verified_at');

    expect($stored)->not->toBeNull()
        ->and(Carbon::parse($stored)->equalTo($verifiedAt))->toBeTrue();
});

it('treats existing accounts with a pending address as verified once', function (): void {
    $migration = require database_path('migrations/2026_12_06_000001_add_sign_in_methods_to_users_table.php');
    $user = User::factory()->create(['email_verified_at' => null]);

    $migration->down();
    $migration->up();

    // A false "verified once" only asks for a proof; a false "never verified" hands the account over.
    expect(DB::table('users')->where('id', $user->id)->value('email_first_verified_at'))->not->toBeNull();
});

it('sets email_first_verified_at on the first verification only', function (): void {
    $user = User::factory()->unverified()->create();

    $user->markEmailAsVerified();
    $first = $user->fresh()->email_first_verified_at;

    expect($first)->not->toBeNull();

    $this->travel(2)->days();

    $user->forceFill(['email_verified_at' => null])->save();
    $user->markEmailAsVerified();

    expect($user->fresh()->email_first_verified_at->equalTo($first))->toBeTrue();
});

it('allows a user without a password', function (): void {
    $user = User::factory()->create(['password' => null]);

    expect($user->fresh()->hasPassword())->toBeFalse()
        ->and(User::factory()->create()->hasPassword())->toBeTrue();
});

it('counts every sign-in method', function (): void {
    $user = User::factory()->create();
    Passkey::factory()->count(2)->for($user)->create();
    SocialIdentity::factory()->for($user)->create(['provider' => 'github']);

    expect($user->signInMethodCount())->toBe(4);

    $user->forceFill(['password' => null])->save();

    expect($user->fresh()->signInMethodCount())->toBe(3);
});

it('issues a jwt with a custom purpose, claims and lifetime', function (): void {
    $user = User::factory()->create();

    $jwt = $user->createJwtToken('social-link', ['provider' => 'google'], 10);
    $decoded = JWT::decode($jwt, new Key(User::jwtSecret(), 'HS256'));

    expect($decoded->purpose)->toBe('social-link')
        ->and($decoded->provider)->toBe('google')
        ->and($decoded->sub)->toBe($user->id)
        ->and($decoded->exp - $decoded->iat)->toBe(600);
});

it('keeps the default jwt a two-factor challenge', function (): void {
    $user = User::factory()->create();

    $decoded = JWT::decode($user->createJwtToken(), new Key(User::jwtSecret(), 'HS256'));

    expect($decoded->purpose)->toBe('2fa')
        ->and($decoded->exp - $decoded->iat)->toBe((int) config('auth.jwt.ttl', 5) * 60);
});

it('makes the password required again when rolled back, locking password-less accounts', function (): void {
    $migration = require database_path('migrations/2026_12_06_000001_add_sign_in_methods_to_users_table.php');
    $passwordless = User::factory()->create(['password' => null]);

    $migration->down();

    $column = collect(Schema::getColumns('users'))->firstWhere('name', 'password');
    $stored = DB::table('users')->where('id', $passwordless->id)->value('password');

    expect($column['nullable'])->toBeFalse()
        ->and($stored)->not->toBeNull()
        ->and(Hash::check('', $stored))->toBeFalse();

    $migration->up();
});
