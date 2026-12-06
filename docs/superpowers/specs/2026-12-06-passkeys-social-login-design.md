# Passkeys and social login (Google, GitHub): design

Status: requested by the owner on 2026-12-06, decisions below agreed in conversation. No code is written yet.

## Intent

Let people sign in to Kule with a passkey or with their Google or GitHub account, in addition to e-mail and password. The backend is generic auth, so it belongs to **laravel-saas-boilerplate** (upstream PR first, then merged into `kule`, the same flow as `docs/BOILERPLATE_GAPS.md`). `kule-fe` gets the screens.

## Goals

- Sign up and sign in with Google or GitHub.
- Register passkeys on an account and sign in with one (discoverable credentials, no e-mail typed).
- Accounts without a password are first-class: every sensitive action works for them.
- Secure by default, because the boilerplate is a starter other projects copy.

## Non-goals

- Other providers (Apple, Microsoft, GitLab…). The provider layer must make adding one a config entry plus a small class, but none ships now.
- Passkey as a *second* factor after a password (a "use a passkey" option on the 2FA challenge).
- An `auto_link` switch for linking social accounts by verified e-mail without confirmation.
- Organization-level "require 2FA / require passkey" policies.

## Anti-goals (a failure even if it works)

- An account can be taken over by adding the victim's e-mail address to a Google/GitHub account.
- A stolen API token is enough to change the e-mail, disable 2FA, delete the account or remove a sign-in method.
- Browsers talk to the API host directly (`deploy/Caddyfile` keeps it closed to everything but webhooks, heartbeats, inbound and `/up`).
- A user can lock themselves out by removing their last sign-in method.
- Existing boilerplate consumers break: `current_password` keeps working everywhere it works today.

## Current state (what this builds on)

- `src/Features/Auth/*`: stateless Sanctum tokens (`LoginUserHandler::issueToken`). With TOTP on, login returns a short-lived JWT challenge (`User::createJwtToken`, firebase/php-jwt) that `POST /api/v1/2fa/challenge` exchanges for a token.
- `users.password` is `NOT NULL`. Four requests check `current_password:sanctum`: `DisableTwoFactorRequest`, `ChangePasswordRequest`, `UpdateProfileRequest` (e-mail change), `GdprDeleteRequest`.
- `kule-fe` is a BFF: `src/app/api/auth/*` route handlers call the API over `api.internal:8081` and store the token in an httpOnly cookie (`src/lib/session-cookies.ts`); the 2FA challenge goes in `CHALLENGE_COOKIE`.

## Decisions

### 1. Social accounts and existing e-mail addresses (agreed: "confirm once")

On a social callback, with the provider's e-mail address:

| Situation | Result |
|-----|-----|
| Provider says the e-mail is not verified (Google `email_verified`; GitHub: the primary address in `/user/emails` with `verified: true`) | Refused. |
| Identity (`provider`, `provider_user_id`) already linked | Sign in that user. |
| No Kule user with that e-mail | Create the user: no password, `email_verified_at = now()`, then the existing onboarding (organization creation). |
| Kule user exists, **e-mail verified** | `link_required`: a short-lived link ticket. The user proves the account once (password, passkey, or TOTP if enabled; see §2 methods); then the identity is linked and they are signed in. Later sign-ins go straight through. |
| Kule user exists, e-mail currently unverified but **verified before** (`email_first_verified_at` set, e.g. after an e-mail change) | Treated like a verified account: `link_required`. Never a takeover: a mistyped new address owned by someone else must not hand them the account. |
| Kule user exists, **e-mail never verified** (`email_first_verified_at` null) | Provider proof wins (pre-account-takeover defence): link, then clear the password, revoke all tokens, disable TOTP and delete its secret and recovery codes, delete all passkeys and other social identities, mark the e-mail verified, sign in. Organization memberships stay. Audit-logged as a takeover. |

**Factor gating (agreed).** Enabling TOTP, registering a passkey and linking a social identity from settings require a verified e-mail. An attacker who pre-registers the victim's address therefore cannot plant factors; the wipe above is defence in depth. This also closes the same gap in today's forgot-password path.

**`email_first_verified_at` (agreed).** New nullable timestamp on `users`, set the first time the e-mail is verified (verification link, social sign-up, takeover) and never cleared by an e-mail change. The migration backfills it from `email_verified_at`.

**Link confirmation (`link_required`)** (Claude's call, review it): accepted proofs are password, passkey, or a 6-digit code e-mailed to the account, only while the account's current address is verified (after an e-mail change the code would reach whoever owns the new, unproven address; found in the final review). TOTP is not a proof on its own here. After the proof, §3 applies as for any sign-in: a passkey proof signs in directly; a password or e-mail-code proof on an account with TOTP continues to the 2FA challenge.

Every link sends a "GitHub/Google was connected to your account" e-mail and writes an audit log entry. Linking is keyed on the provider's stable user id, never on the e-mail after the first link; an e-mail change at the provider does not move the identity.

Best-practice note: Auth.js refuses same-e-mail sign-ins by default, Auth0 recommends user-initiated linking; Clerk/Supabase/Firebase auto-link verified e-mails. "Confirm once" is the conservative camp, chosen because a Kule account controls an organization, billing and webhooks.

### 2. Accounts without a password: identity confirmation ("sudo mode")

- `users.password` becomes nullable.
- New `POST /api/v1/auth/confirm` takes one proof: `password`, a passkey assertion, a TOTP code (if 2FA is on), or a 6-digit code e-mailed by `POST /api/v1/auth/confirm/email-code`. On success the current token is marked confirmed for 10 minutes (config).
- `GET /api/v1/auth/confirm/methods` lists the methods this user actually has, so the UI only shows those.
- The four sensitive requests accept either a fresh confirmation or `current_password` (backwards compatible). Removing a sign-in method, linking/unlinking a provider, and adding/removing a passkey also require confirmation.
- Social re-login is **not** a confirmation method: GitHub cannot force re-authentication, so a stolen token plus an open GitHub session would pass.
- "Set a password" for a password-less user: the change-password endpoint without `current_password`, requires confirmation.
- The last sign-in method (password, passkey, linked provider) cannot be removed.
- Forgot-password works for password-less users and sets their first password (control of the e-mail already means control of the account).
- GDPR export includes linked identities and passkey metadata (not keys); erasure deletes them (`ExportsUserData` contributor and the erasure handler).

### 3. Two-factor authentication

- Social sign-in for a user with TOTP returns the same 2FA challenge as a password login; the existing `/2fa/challenge` endpoint and `kule-fe` two-factor page are reused.
- Passkey sign-in skips TOTP: a passkey is possession plus user verification. WebAuthn runs with `userVerification: "required"`; an assertion without the UV flag is rejected.
- TOTP is also an identity-confirmation method (§2).

### 4. Passkeys (WebAuthn)

- Relying party id and allowed origins are config (`WEBAUTHN_RP_ID`, `WEBAUTHN_ORIGINS`); Kule sets `kule.watch` and its frontend origin(s). The RP name defaults to `APP_NAME`.
- Registration: authenticated, requires confirmation. Resident (discoverable) keys required, UV required, attestation `none`. A user names each passkey; the list shows name, created and last-used dates.
- Sign-in: usernameless (`allowCredentials` empty) so the browser offers its passkeys; the sign-in form also supports conditional UI (`autocomplete="username webauthn"`).
- Challenges are single-use, stored server-side (cache) for 5 minutes, keyed by an opaque id the BFF keeps in an httpOnly cookie.
- Signature counter is stored and checked (a counter that goes backwards on a non-zero counter is rejected and audit-logged).
- Library: evaluate `laragear/webauthn` and `web-auth/webauthn-lib` for Laravel 13 / PHP 8.4 support during planning; prefer the lower-level library if the Laravel package forces session guards or its own routes.

### 5. OAuth flow (agreed: approach A)

Callback lands on the frontend; Laravel does the token exchange.

1. `GET kule.watch/api/auth/oauth/{provider}` (Next.js) calls `POST /api/v1/auth/oauth/{provider}/redirect` over the internal network with the frontend callback URL. Laravel checks the URL against `auth.social.redirect_uris` (open-redirect guard), builds the authorize URL with `state` and PKCE, keeps the verifier in cache keyed by `state` (10 min), and returns `{url, state}`.
2. Next.js puts `state` in an httpOnly, `SameSite=Lax` cookie and redirects the browser to the provider.
3. Provider returns to `kule.watch/api/auth/oauth/{provider}/callback?code&state`. Next.js rejects a `state` that differs from the cookie (login CSRF), then posts `{code, state, redirect_uri}` to `POST /api/v1/auth/oauth/{provider}/callback`.
4. Laravel exchanges the code (Socialite, stateless, PKCE), applies §1, and returns one of: `token`, `two_factor` (challenge JWT), `link_required` (link ticket JWT with its own purpose claim, 10 min), or `token` plus `new_user: true`.
5. Next.js sets the session or challenge cookie and redirects (dashboard, two-factor page, link-confirmation page, or onboarding). Errors redirect to the login page with a reason code.

Scopes: Google `openid email profile`; GitHub `read:user user:email`. Provider client id/secret are env config; a provider without credentials is disabled and absent from `GET /api/v1/auth/providers`, which the login page reads.

No Caddy change: no browser or provider calls the API host. Registered redirect URIs at Google/GitHub: `https://kule.watch/api/auth/oauth/{google|github}/callback` (plus local dev URLs).

## Data model (boilerplate)

- `users.password` nullable.
- `users.email_first_verified_at` nullable timestamp, backfilled from `email_verified_at` (§1).
- `social_identities`: `user_id`, `provider`, `provider_user_id`, `email` (at link time), timestamps; unique (`provider`, `provider_user_id`); one identity per provider per user.
- `passkeys` (or the chosen library's table): `user_id`, credential id (unique), public key, sign counter, transports, AAGUID, `name`, `last_used_at`, timestamps.

## kule-fe

- Login and register pages: "Continue with Google / GitHub" and "Sign in with a passkey", shown only for enabled providers; conditional-UI passkey autofill on the e-mail field.
- New pages: link confirmation (after `link_required`), identity confirmation dialog (reused by every sensitive action).
- Settings → a "Sign-in methods" section: password (set/change), passkeys (add, rename, remove), Google/GitHub (connect, disconnect), with the last-method guard explained inline.
- Existing settings that ask for the current password switch to the confirmation dialog.
- UI follows the design law in the user's global instructions (real Google/GitHub marks, no icon tiles, no pill chips).
- New strings in every locale under `messages/`.

## Delivery

1. Boilerplate PR (backend, tests on SQLite and PostgreSQL, README section, `.env.example`).
2. Merge the boilerplate into `kule`; Kule config (`WEBAUTHN_RP_ID`, provider env keys, redirect URIs).
3. `kule-fe` PR.
4. Manual production steps listed in the merge message: Google and GitHub OAuth apps, env keys in `/opt/kule/.env`, `up -d --no-deps app queue scheduler`, frontend env if any.

## Left to the builder

- Keeping an invitation or `next` target across the OAuth round trip (carry it in the BFF state cookie).
- Soft-deleted users vs. the unique e-mail index when a social sign-up reuses an address.

- Exact endpoint names and response shapes, as long as they follow the existing `api/v1` and `ApiError` conventions.
- Whether confirmation is stored on the Sanctum token row or in cache keyed by token id.
- Rate limits (match the existing `throttle:6,1` / `throttle:10,1` style).
- Which WebAuthn library, within §4's constraints.
- Event names, following the existing `LoginSucceeded` / `LoginFailed` pattern (social and passkey sign-ins dispatch `LoginSucceeded` with their guard/method).

## Approaches considered

**Account linking.** A) auto-link on verified e-mail: smoothest, trusts the provider's view of today's e-mail ownership. B) never link, the user links from settings after a password login: safest, most friction. C) link after proving the existing account once: chosen, with the unverified-account exception that makes the pre-hijack attack fail.

**Password-less accounts.** Force social sign-ups to set a password: defeats the feature. E-mail code for every sensitive action: works but slow for users who have a passkey or TOTP. Chosen: one confirmation step accepting any proof the user has.

**OAuth flow.** A) frontend callback, Laravel exchanges the code: chosen, keeps secrets and logic in the boilerplate and the API host closed. B) Laravel handles everything on the public API host: needs a Caddy allow-list entry and a second hand-off code to the frontend. C) Auth.js in Next.js passes a verified identity to Laravel: Laravel would have to trust the frontend, and the feature would not be in the boilerplate.
