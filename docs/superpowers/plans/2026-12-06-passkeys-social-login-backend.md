# Passkeys and Social Login — Backend Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add Google/GitHub sign-in, passkeys and an identity-confirmation step to laravel-saas-boilerplate, then merge it into `kule`.

**Architecture:** Four new vertical slices under `src/Features/Auth` (`ConfirmIdentity`, `SocialLogin`, `Passkeys`, `SignInMethods`) plus shared support in `src/Features/Auth/Shared`. Everything is stateless (Sanctum tokens, cache, purpose-scoped JWTs); no session. The frontend BFF is the only browser-facing client; OAuth callbacks land on the frontend and are forwarded here.

**Tech Stack:** PHP 8.4, Laravel 13, Sanctum 4, Pest 4, `laravel/socialite` ^5.33, `web-auth/webauthn-lib` ^5.3, firebase/php-jwt (already present).

**Spec:** `docs/superpowers/specs/2026-12-06-passkeys-social-login-design.md` (in `kule`). Read it before any task.

**Where:** Tasks 1–10 run in a fresh clone of `git@github.com:onurkacmaz/laravel-saas-boilerplate.git` on branch `feat/passkeys-social-login`; its layout matches `kule` (`src/Features/...`, `app/Models/User.php`, `bootstrap/providers.php`). Task 11 runs in `kule`.

## Global Constraints

- `current_password` keeps working on every endpoint that accepts it today (backwards compatible).
- Identity confirmation lasts `auth.confirmation.ttl` = 10 minutes, per Sanctum token.
- OAuth `state` + PKCE verifier live 10 minutes in cache, single use. Passkey challenges live 5 minutes, single use.
- Link tickets are JWTs with `purpose: 'social-link'`, 10 minutes. The existing 2FA JWT keeps `purpose: '2fa'`; a JWT of one purpose must be rejected by the other's endpoint.
- WebAuthn: `userVerification: required`, `residentKey: required`, attestation `none`; RP id `config('webauthn.rp_id')`, origins `config('webauthn.origins')`.
- Scopes: Google `openid email profile`; GitHub `read:user user:email`.
- A provider without client id and secret is disabled everywhere (absent from `/auth/providers`, its routes answer 404).
- Enabling TOTP, registering a passkey and connecting a provider require a verified e-mail (`verified` middleware). Registering a passkey and connecting a provider also require a fresh confirmation; enabling TOTP does not (it already ends with a TOTP confirmation, and existing clients keep working).
- Responses use the existing envelope (`status`, `message`, `data`) and `Infrastructure\...\ApiError` for errors.
- Every test suite run must pass on SQLite **and** PostgreSQL (`docker run -d -p 5432:5432 -e POSTGRES_PASSWORD=secret postgres:16`, then `DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_DATABASE=postgres DB_USERNAME=postgres DB_PASSWORD=secret vendor/bin/pest`).
- Code, commits and PR text in English.

## Review Focus

1. A Google account whose e-mail matches a Kule user whose e-mail was verified once and then changed (now unverified) → must get `link_required`, never a takeover. Test in Task 6.
2. A link ticket replayed after it was used, or a 2FA JWT sent as a link ticket → 401. Test in Task 6.
3. A passkey assertion whose credential belongs to user B used to confirm user A's link or session → rejected. Test in Task 7.
4. Removing the last sign-in method (user with only GitHub, user with only one passkey and no password) → 422. Test in Task 9.
5. OAuth callback with a `redirect_uri` not in `auth.social.redirect_uris`, or a `state` already used / issued for another provider → 422 without contacting the provider. Test in Task 5.

---

### Task 1: Schema and User model groundwork

**Files:**
- Create: `database/migrations/2026_12_06_000001_add_sign_in_methods_to_users_table.php`
- Create: `database/migrations/2026_12_06_000002_create_social_identities_table.php`
- Create: `database/migrations/2026_12_06_000003_create_passkeys_table.php`
- Create: `src/Features/Auth/Shared/Models/SocialIdentity.php`, `src/Features/Auth/Shared/Models/Passkey.php`
- Create: `database/factories/SocialIdentityFactory.php`, `database/factories/PasskeyFactory.php`
- Modify: `app/Models/User.php`
- Test: `src/Features/Auth/Shared/Tests/Feature/UserSignInMethodsTest.php`

**Interfaces:**
- Produces:
  - `users.password` nullable; `users.email_first_verified_at` nullable timestamp (backfilled `= email_verified_at`).
  - `social_identities`: uuid `id`, `user_id` (fk, cascade), `provider` string(32), `provider_user_id` string, `email` string, timestamps; unique(`provider`,`provider_user_id`), unique(`user_id`,`provider`).
  - `passkeys`: uuid `id`, `user_id` (fk, cascade), `credential_id` string unique (base64url), `public_key` text, `sign_count` unsigned bigint, `transports` json nullable, `aaguid` string nullable, `name` string(100), `last_used_at` nullable, timestamps.
  - `User::socialIdentities(): HasMany`, `User::passkeys(): HasMany`, `User::hasPassword(): bool`, `User::signInMethodCount(): int` (password counts 1, each passkey 1, each identity 1).
  - `User::markEmailAsVerified(): bool` override that also sets `email_first_verified_at` when null.
  - `User::createJwtToken(string $purpose = '2fa', array $claims = [], ?int $ttlMinutes = null): string` — `jwtPayload()` takes the same arguments; default call is byte-for-byte today's token.

- [ ] **Step 1: Write failing tests** — `it('backfills email_first_verified_at')` (create user with `email_verified_at`, run migration fresh, assert equal); `it('sets email_first_verified_at on first verification only')` (unverified user → `markEmailAsVerified()` sets it; set `email_verified_at = null`, verify again → timestamp unchanged); `it('allows a user without a password')` (`User::factory()->create(['password' => null])->hasPassword()` is false); `it('counts sign-in methods')` (password + 2 passkeys + 1 identity = 4); `it('issues jwt with custom purpose and claims')` (decode, assert `purpose === 'social-link'`, extra claim present, `exp - iat === 600` for `ttlMinutes: 10`).
- [ ] **Step 2: Run** `vendor/bin/pest src/Features/Auth/Shared/Tests` — expect FAIL.
- [ ] **Step 3: Implement** migrations, models (`HasUuids`, `$hidden = ['public_key']` on Passkey), factories, User changes. Backfill in the migration's `up()` with one `UPDATE users SET email_first_verified_at = email_verified_at`.
- [ ] **Step 4: Run** the new tests and the whole suite on SQLite and PostgreSQL — expect PASS (existing 2FA tests prove the default JWT is unchanged).
- [ ] **Step 5: Commit** `feat(auth): add sign-in method schema and user helpers`.

### Task 2: Identity proofs and confirmation (`ConfirmIdentity` slice)

**Files:**
- Create: `config/auth.php` keys `confirmation.ttl` (minutes, default 10, env `AUTH_CONFIRMATION_TTL`), `confirmation.email_code_ttl` (10).
- Create: `src/Features/Auth/Shared/Support/IdentityProof.php`, `src/Features/Auth/Shared/Support/EmailCode.php`, `src/Features/Auth/Shared/Support/IdentityConfirmation.php`
- Create: `src/Features/Auth/Shared/Notifications/EmailCodeNotification.php`
- Create: `src/Features/Auth/ConfirmIdentity/{Application,Providers,Routes,Tests}/...`
- Modify: `bootstrap/providers.php`, `app/Providers/AppServiceProvider.php` (rate limiter `confirm`: 5/min by user id)
- Test: `src/Features/Auth/ConfirmIdentity/Tests/Feature/ConfirmIdentityTest.php`

**Interfaces:**
- Consumes: Task 1 (`hasPassword`, `passkeys`).
- Produces:
  - `EmailCode::send(User $user, string $purpose): void` — 6 digits, stored hashed in cache `email-code:{purpose}:{user_id}`, 5 wrong attempts burn it. `EmailCode::verify(User $user, string $purpose, string $code): bool` (single use).
  - `IdentityProof::verify(User $user, array $proof, string $emailCodePurpose): bool` — `$proof` is one of `['password' => string]`, `['code' => string]` (TOTP, uses the same replay guard as `TwoFactorLoginHandler::hasValidCode`, extract it to `TwoFactor::verifyFreshCode(User, string): bool`), `['email_code' => string]`, `['passkey' => ['challenge_id' => string, 'credential' => array]]` (delegates to Task 7's `PasskeyAssertions::verifyFor(User, ...)`; until Task 7 lands, return false for this key). `IdentityProof::methods(User $user): list<string>` — subset of `['password','passkey','totp','email_code']`, `email_code` always present.
  - `IdentityConfirmation::confirm(PersonalAccessToken $token): void`, `::isConfirmed(?PersonalAccessToken $token): bool` — cache key `auth-confirmed:{token_id}`, TTL `auth.confirmation.ttl`.
  - Middleware alias `identity.confirmed` → 423 `{"status":"error","message":"Confirm your identity to continue.","data":{"confirmation_required":true}}` when not confirmed.
  - Routes (`auth:sanctum`): `GET /api/v1/auth/confirm/methods` → `data.methods`; `POST /api/v1/auth/confirm/email-code` (throttle `confirm`) → 202; `POST /api/v1/auth/confirm` body = one proof → 200 `data.confirmed_until` (ISO-8601) or 422 `errors.proof`.

- [ ] **Step 1: Write failing tests** — methods for a password-less user without TOTP/passkeys = `['email_code']`; methods for password + TOTP user = `['password','totp','email_code']`; wrong password → 422 and not confirmed; right password → 200 and `IdentityConfirmation::isConfirmed($token)` true; email code: `Notification::fake()`, request code, read it from the notification, confirm → 200; same code again → 422; 6th wrong code after 5 → original code also rejected; TOTP code replay within 2 minutes → 422; confirmation expires after `travel(11)->minutes()`; confirmation on token A does not confirm token B of the same user; route guarded by `identity.confirmed` returns 423 before and 200 after (register a throwaway test route in the test).
- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement** the three support classes, notification (subject "Your confirmation code", code in body, valid 10 minutes), controller, routes, provider, middleware alias registration in the slice provider.
- [ ] **Step 4: Run** slice tests + `src/Features/Auth/Login` (TOTP helper extraction must not break them) — PASS.
- [ ] **Step 5: Commit** `feat(auth): add identity confirmation`.

### Task 3: Sensitive endpoints accept confirmation; password-less accounts

**Files:**
- Modify: `src/Features/Auth/ChangePassword/Application/ChangePasswordRequest.php`, `ChangePasswordController.php`
- Modify: `src/Features/Auth/UpdateProfile/Application/UpdateProfileRequest.php`
- Modify: `src/Features/Auth/TwoFactorAuth/Application/DisableTwoFactorRequest.php`, `src/Features/Auth/TwoFactorAuth/Routes/api.php`
- Modify: `src/Features/Compliance/GdprDelete/Application/GdprDeleteRequest.php`
- Modify: `src/Features/Auth/PasswordReset/...` only if a test shows a null password breaks it.
- Modify: `src/Features/Auth/Login/Application/LoginUserHandler.php` (null password never matches; still runs the dummy hash)
- Test: extend `UpdateProfileTest.php`; create `src/Features/Auth/ChangePassword/Tests/Feature/ChangePasswordTest.php`, `src/Features/Auth/TwoFactorAuth/Tests/Feature/TwoFactorGatingTest.php`, `src/Features/Compliance/GdprDelete/Tests/Feature/GdprDeleteConfirmationTest.php`

**Interfaces:**
- Consumes: `IdentityConfirmation::isConfirmed($request->user()->currentAccessToken())`.
- Produces: rule pattern used by all four requests — `current_password` (GDPR: `password`) is `required` unless confirmed; when present it is still checked with `current_password:sanctum`. Change-password: `different:current_password` only when `current_password` present; a user with `hasPassword() === false` sets a first password with confirmation only.

- [ ] **Step 1: Write failing tests** — for each of change-password, e-mail change, 2FA disable, GDPR delete: (a) old body with `current_password` still works; (b) no password + confirmed token works; (c) no password + unconfirmed → 422 on the password field. Plus: password-less user sets first password after confirmation → can log in with it; password-less user `POST /auth/login` with any password → 401 (same message as today); `POST /2fa/enable` by an unverified user → 403 and by a verified user → 200 as today; forgot-password + reset for a password-less user sets a password.
- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement** the rule changes; add `verified` middleware to `/2fa/enable` and `/2fa/confirm` only.
- [ ] **Step 4: Run** full suite, SQLite and PostgreSQL — PASS.
- [ ] **Step 5: Commit** `feat(auth): accept identity confirmation on sensitive actions`.

### Task 4: Social provider layer

**Files:**
- Modify: `composer.json` (`laravel/socialite: ^5.33`)
- Create: `config/social.php` — `providers.google|github` each `client_id`, `client_secret` from env (`GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GITHUB_CLIENT_ID`, `GITHUB_CLIENT_SECRET`); `redirect_uris` from env `SOCIAL_REDIRECT_URIS` (comma-separated, exact match); `state_ttl` 10.
- Create: `src/Features/Auth/SocialLogin/Infrastructure/{SocialProviders.php,ProviderUser.php,GoogleProvider.php,GithubProvider.php,PkceState.php}`
- Modify: `.env.example`
- Test: `src/Features/Auth/SocialLogin/Tests/Unit/SocialProvidersTest.php`

**Interfaces:**
- Produces:
  - `final readonly class ProviderUser { string $provider; string $id; string $email; bool $emailVerified; string $name; }`
  - `SocialProviders::enabled(): list<string>`; `::isEnabled(string $provider): bool`; `::authorizeUrl(string $provider, string $redirectUri, string $state, string $codeChallenge): string`; `::userFromCode(string $provider, string $code, string $redirectUri, string $codeVerifier): ProviderUser`.
  - `PkceState::issue(string $provider, string $redirectUri, string $intent, ?string $userId): array{state: string, challenge: string}` (stores `{provider, redirect_uri, intent, user_id, verifier}` under `oauth-state:{state}`); `PkceState::pull(string $state): ?array` (single use via `Cache::pull`).
  - `GoogleProvider`/`GithubProvider` extend Socialite's, stateless, and override `getCodeFields()` / `getTokenFields()` so the PKCE challenge/verifier come from the arguments above, not the session. Google `emailVerified` = `email_verified` claim. GitHub always calls `GET /user/emails` and uses the address with `primary && verified`; none → `emailVerified false`.

- [ ] **Step 1: Write failing tests** with `Http::fake()` for Google token + userinfo and GitHub token + `/user` + `/user/emails`: Google `email_verified: false` → `emailVerified` false; GitHub primary unverified, secondary verified → `emailVerified` false; token request body contains `code_verifier`; authorize URL contains `code_challenge_method=S256`, `state`, the scopes from Global Constraints; `enabled()` drops a provider with an empty secret; `PkceState::pull` twice → second null.
- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement.** Note: Socialite's built-in PKCE reads the verifier from the session, which this API does not have; that is why the providers are subclassed.
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat(auth): add stateless google and github providers`.

### Task 5: OAuth redirect and callback endpoints

**Files:**
- Create: `src/Features/Auth/SocialLogin/Application/{ProvidersController.php,RedirectController.php,CallbackController.php,SocialSignIn.php,SocialSignInResult.php}`, `Routes/api.php`, `Providers/SocialLoginServiceProvider.php`
- Create: `src/Features/Auth/SocialLogin/Notifications/SignInMethodAddedNotification.php`
- Modify: `bootstrap/providers.php`, `app/Providers/AppServiceProvider.php` (limiter `oauth`: 20/min by IP)
- Test: `src/Features/Auth/SocialLogin/Tests/Feature/OAuthFlowTest.php`

**Interfaces:**
- Consumes: Task 4, `LoginUserHandler::issueToken`, `User::createJwtToken`.
- Produces:
  - `GET /api/v1/auth/providers` → `data.providers: list<string>`.
  - `POST /api/v1/auth/oauth/{provider}/redirect` `{redirect_uri, intent: 'login'|'connect'}` → `data: {url, state}`. `intent=connect` requires `auth:sanctum`, `verified`, `identity.confirmed` (checked in the controller when intent is connect; the route itself is public).
  - `POST /api/v1/auth/oauth/{provider}/callback` `{code, state, redirect_uri}` → `data.result` is one of:
    - `authenticated`: `data.token`, `data.new_user: bool` (+ `UserResource` fields as login does)
    - `two_factor_required`: `data.token` (the `2fa` JWT), status 202
    - `link_required`: `data.ticket`, `data.email`, `data.provider`, `data.methods` (from `IdentityProof::methods`, without `totp`)
    - `connected`: for `intent=connect`
  - `SocialSignIn::handle(ProviderUser $user, array $state): SocialSignInResult` — the §1 decision table lives here and only here (Task 6 adds the existing-account branches; this task covers new user, existing identity, unverified provider e-mail, connect).
  - Events: `LoginSucceeded::dispatch('social:'.$provider, $user, false)`; audit actions `auth.social.linked`, `auth.social.signed_up`.

- [ ] **Step 1: Write failing tests** (provider calls faked via a bound fake `SocialProviders`): unknown or disabled provider → 404; `redirect_uri` not allowed → 422 and no cache entry; callback with unknown/used state → 422; state issued for google sent to github callback → 422; `redirect_uri` differing from the one stored with the state → 422; unverified provider e-mail → 422 `errors.email`; new e-mail → user created with `password` null, `email_verified_at` and `email_first_verified_at` set, `new_user: true`, identity row exists, `UserRegisterSucceeded` dispatched so onboarding/welcome run; existing identity → `authenticated` for that user even if the provider e-mail changed; existing identity + TOTP enabled → 202 `two_factor_required` and that JWT works on `/2fa/challenge`; `intent=connect` without confirmation → 423, with confirmation → `connected` + `SignInMethodAddedNotification` sent + audit row; connect a provider identity already linked to another user → 422.
- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat(auth): add oauth sign-in endpoints`.

### Task 6: Linking to existing accounts and the never-verified takeover

**Files:**
- Modify: `src/Features/Auth/SocialLogin/Application/SocialSignIn.php`
- Create: `src/Features/Auth/SocialLogin/Application/{LinkAccountController.php,LinkEmailCodeController.php,LinkTicket.php}`, `src/Features/Auth/Shared/Support/RevokeSignInMethods.php`
- Test: `src/Features/Auth/SocialLogin/Tests/Feature/AccountLinkingTest.php`

**Interfaces:**
- Consumes: `IdentityProof::verify($user, $proof, 'social-link')`, `EmailCode::send($user, 'social-link')`.
- Produces:
  - `LinkTicket::issue(User $user, ProviderUser $p): string` (JWT `purpose: social-link`, claims `provider`, `provider_user_id`, `provider_email`, `jti`; 10 min) and `LinkTicket::consume(string $jwt): array{user: User, provider: ProviderUser}` (rejects other purposes, expired, or a `jti` already in cache `link-ticket-used:{jti}`).
  - `POST /api/v1/auth/oauth/link/email-code` `{ticket}` → 202 (throttle `confirm` by ticket subject).
  - `POST /api/v1/auth/oauth/link` `{ticket, password? | email_code? | passkey?}` → same `authenticated` / `two_factor_required` shapes as the callback. Passkey proof → `authenticated` even with TOTP; password or e-mail code + TOTP → `two_factor_required`.
  - `RevokeSignInMethods::forTakeover(User $user): void` — password null, all tokens deleted, TOTP off (`two_factor_enabled/verified` false, secret and recovery codes null), passkeys and social identities deleted; audit `auth.social.takeover`.

- [ ] **Step 1: Write failing tests** — verified Kule user → `link_required` with `methods` = `['password','email_code']`; link with right password → `authenticated`, identity row, notification, audit; wrong password → 422, no identity; same ticket twice → 401; a `2fa` JWT as ticket → 401; expired ticket (`travel(11)->minutes()`) → 401; link via e-mail code; TOTP user links via password → 202 and challenge completes; **Review Focus 1:** user with `email_first_verified_at` set and `email_verified_at` null → `link_required`, password untouched; never-verified user with password, TOTP, a passkey, a GitHub identity and 2 tokens signs in with Google → `authenticated`, and afterwards password null, `tokens()->count()` = 1 (the new one), TOTP off, 0 passkeys, only the Google identity, `email_verified_at` and `email_first_verified_at` set, organization memberships unchanged.
- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** slice + full suite on SQLite and PostgreSQL — PASS.
- [ ] **Step 5: Commit** `feat(auth): link social accounts to existing users safely`.

### Task 7: WebAuthn server and passkey sign-in

**Files:**
- Modify: `composer.json` (`web-auth/webauthn-lib: ^5.3`)
- Create: `config/webauthn.php` — `rp_id` (env `WEBAUTHN_RP_ID`, default host of `app.url`), `rp_name` (`APP_NAME`), `origins` (env `WEBAUTHN_ORIGINS`, comma-separated), `challenge_ttl` 5.
- Create: `src/Features/Auth/Passkeys/Infrastructure/{WebAuthnServer.php,ChallengeStore.php}`, `src/Features/Auth/Passkeys/Application/{PasskeyAssertions.php,AssertionOptionsController.php,PasskeyLoginController.php}`, `Routes/api.php`, `Providers/PasskeysServiceProvider.php`
- Modify: `src/Features/Auth/Shared/Support/IdentityProof.php` (wire the `passkey` proof), `bootstrap/providers.php`, `.env.example`
- Test: `src/Features/Auth/Passkeys/Tests/Feature/PasskeyLoginTest.php`, `src/Features/Auth/Passkeys/Tests/Support/VirtualAuthenticator.php`

**Interfaces:**
- Produces:
  - `ChallengeStore::put(string $type, string $challenge, ?string $userId): string` (returns opaque `challenge_id`, key `webauthn:{id}`, TTL `challenge_ttl`); `::pull(string $challengeId, string $type): ?array{challenge: string, user_id: ?string}`.
  - `WebAuthnServer::creationOptions(User $user, string $challenge): array` (JSON-ready; `excludeCredentials` = user's passkeys); `::requestOptions(string $challenge, ?User $user): array` (`allowCredentials` empty when `$user` null); `::verifyAttestation(array $credential, string $challenge): array{credential_id, public_key, sign_count, transports, aaguid}`; `::verifyAssertion(array $credential, string $challenge, Passkey $passkey): int` (new sign count). Both verify methods throw `InvalidPasskeyException` on any failure, including missing UV flag and origin not in `webauthn.origins`.
  - `PasskeyAssertions::verifyFor(?User $expected, string $challengeId, array $credential): User` — looks up the passkey by credential id, rejects when `$expected` is given and differs (Review Focus 3), checks counter (stored > 0 and new ≤ stored → reject + audit `auth.passkey.counter_mismatch`), updates `sign_count` and `last_used_at`.
  - `POST /api/v1/auth/passkeys/assertion-options` `{}` or authenticated → `data: {challenge_id, options}` (public; when called with a valid bearer token, `allowCredentials` lists that user's passkeys).
  - `POST /api/v1/auth/passkeys/login` `{challenge_id, credential}` → login response shape with `two_factor_required: false` always; `LoginSucceeded::dispatch('passkey', $user, false)`.
- `VirtualAuthenticator` (test support): generates an ES256 key pair with `openssl_pkey_new`, builds `attestationObject` (fmt `none`) and assertion responses with flags UP|UV (option to drop UV), signs `authenticatorData || sha256(clientDataJSON)`.

- [ ] **Step 1: Write failing tests** — register via `VirtualAuthenticator` against `creationOptions` + `verifyAttestation` directly (registration endpoint comes in Task 8), then: login → 200 token; same `challenge_id` twice → 422; challenge after 6 minutes → 422; assertion without UV → 422; `clientDataJSON.origin` = `https://evil.test` → 422; unknown credential → 422; counter going backwards → 422 + audit row; **Review Focus 3:** `IdentityProof::verify($userA, ['passkey' => ...userB's assertion...])` → false; TOTP user logs in with passkey → token, no 2FA.
- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement** using webauthn-lib 5's `CeremonyStepManagerFactory`, `AuthenticatorAttestationResponseValidator`, `AuthenticatorAssertionResponseValidator` and `WebauthnSerializerFactory` for JSON (de)serialization. Store credential ids and keys base64url.
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat(auth): add passkey sign-in`.

### Task 8: Passkey management

**Files:**
- Create: `src/Features/Auth/Passkeys/Application/{RegistrationOptionsController.php,StorePasskeyController.php,UpdatePasskeyController.php,DeletePasskeyController.php}`, `src/Features/Auth/Shared/Resources/PasskeyResource.php`
- Modify: `src/Features/Auth/Passkeys/Routes/api.php`
- Test: `src/Features/Auth/Passkeys/Tests/Feature/ManagePasskeysTest.php`

**Interfaces:**
- Produces (all `auth:sanctum`):
  - `POST /api/v1/auth/passkeys/registration-options` (`verified`, `identity.confirmed`) → `data: {challenge_id, options}`.
  - `POST /api/v1/auth/passkeys` `{challenge_id, credential, name}` (`verified`, `identity.confirmed`; `name` required, max 100) → 201 `PasskeyResource {id, name, created_at, last_used_at}`; notification `SignInMethodAddedNotification`; audit `auth.passkey.added`.
  - `PATCH /api/v1/auth/passkeys/{passkey}` `{name}` → 200 (no confirmation needed).
  - `DELETE /api/v1/auth/passkeys/{passkey}` (`identity.confirmed`) → 204; 422 if it is the last sign-in method (`signInMethodCount() === 1`); audit `auth.passkey.removed`.

- [ ] **Step 1: Write failing tests** — unverified user → 403; unconfirmed → 423; full registration with `VirtualAuthenticator` → 201 and then login works; challenge issued for user A used by user B → 422; registering the same credential twice → 422; rename; another user's passkey → 404; delete last method → 422; delete with a password present → 204.
- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat(auth): manage passkeys`.

### Task 9: Sign-in methods overview, disconnect, GDPR

**Files:**
- Create: `src/Features/Auth/SignInMethods/{Application/SignInMethodsController.php,Application/DisconnectProviderController.php,Routes/api.php,Providers/SignInMethodsServiceProvider.php,Tests/Feature/SignInMethodsTest.php}`
- Create: `src/Features/Auth/Shared/Support/SignInMethodsExporter.php` (implements `ExportsUserData`, section `sign_in_methods`)
- Modify: `src/Features/Compliance/GdprDelete/Application/GdprDeleteHandler.php` (delete identities and passkeys in the transaction), `bootstrap/providers.php`

**Interfaces:**
- Produces:
  - `GET /api/v1/auth/sign-in-methods` → `data: {has_password: bool, email_verified: bool, two_factor_enabled: bool, passkeys: PasskeyResource[], providers: [{provider, email, connected_at}], available_providers: list<string>}`.
  - `DELETE /api/v1/auth/oauth/{provider}` (`identity.confirmed`) → 204; 422 when last method; audit `auth.social.unlinked`.

- [ ] **Step 1: Write failing tests** — overview shape for a mixed user; **Review Focus 4:** GitHub-only user disconnects GitHub → 422; one-passkey-no-password user deletes passkey → 422 (Task 8 test reused by name); disconnect with password present → 204; GDPR export contains providers and passkey names but no `public_key`; GDPR erasure removes identities and passkeys.
- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement**; tag the exporter with `UserDataExporter::CONTRIBUTORS` in the slice provider.
- [ ] **Step 4: Run** full suite, SQLite and PostgreSQL; `vendor/bin/phpstan`; `vendor/bin/pint --test` — PASS.
- [ ] **Step 5: Commit** `feat(auth): add sign-in methods overview and gdpr coverage`.

### Task 10: Boilerplate docs and PR

**Files:**
- Modify: `README.md` (section "Social login and passkeys": env keys, redirect URI allow-list, RP id/origins, the linking rules table from spec §1, the confirmation flow), `CHANGELOG.md`, `.env.example`

- [ ] **Step 1:** Write the docs; check every env key in `.env.example` is read by a config file (`grep` each).
- [ ] **Step 2:** Run full suite on both databases, phpstan, pint — PASS; coverage stays ≥ 90% (`vendor/bin/pest --coverage --min=90`).
- [ ] **Step 3:** Commit `docs: document social login and passkeys`, push, open the PR against boilerplate `main`. Stop and ask the owner before merging.

### Task 11: Take the feature into `kule`

**Files (in `kule`):**
- Merge: boilerplate `main` after the PR is merged (`git fetch` the boilerplate remote, merge, as in earlier "Merge the boilerplate's main" commits).
- Modify: `.env.example`, `deploy/` env template if one lists keys, `docs/BOILERPLATE_GAPS.md` (one row: "Found while adding social login" linking the boilerplate PR, only if a gap was found).
- Test: none new; run the whole `kule` suite.

- [ ] **Step 1:** Branch `feat/passkeys-social-login`, merge boilerplate main, resolve conflicts (expect `bootstrap/providers.php`: keep kule's module providers and add the four new slice providers).
- [ ] **Step 2:** Run the kule suite on SQLite and PostgreSQL; `docker compose config` if compose files changed — PASS.
- [ ] **Step 3:** Commit, push, open PR. In the PR body list the manual production steps: create Google and GitHub OAuth apps with redirect URIs `https://kule.watch/api/auth/oauth/google/callback` and `https://kule.watch/api/auth/oauth/github/callback`; add to `/opt/kule/.env`: `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GITHUB_CLIENT_ID`, `GITHUB_CLIENT_SECRET`, `SOCIAL_REDIRECT_URIS=https://kule.watch/api/auth/oauth/google/callback,https://kule.watch/api/auth/oauth/github/callback`, `WEBAUTHN_RP_ID=kule.watch`, `WEBAUTHN_ORIGINS=https://kule.watch`; then `docker compose -f compose.prod.yaml up -d --no-deps app queue scheduler`. No Caddy change. Ask the owner before merging.
