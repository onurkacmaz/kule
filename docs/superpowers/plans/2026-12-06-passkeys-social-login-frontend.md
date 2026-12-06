# Passkeys and Social Login — Frontend Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Google/GitHub buttons, passkey sign-in, account linking, identity confirmation and a "Sign-in methods" settings section in `kule-fe`.

**Architecture:** Sign-in flows get BFF route handlers under `src/app/api/auth/` (they set httpOnly cookies, like `login/route.ts`). Authenticated calls (confirmation, passkey management, sign-in methods) go through the existing `/api/backend/[...path]` proxy with the client `api()` helper. WebAuthn ceremonies run in the browser with `@simplewebauthn/browser`.

**Tech Stack:** Next.js (App Router), TypeScript, next-intl, TanStack Query, react-hook-form + zod, Vitest, `@simplewebauthn/browser` ^13.

**Spec:** `kule/docs/superpowers/specs/2026-12-06-passkeys-social-login-design.md`. **API contract:** `kule/docs/superpowers/plans/2026-12-06-passkeys-social-login-backend.md` (endpoint shapes are in its Interfaces blocks). Starts after backend Task 11 is merged into `kule`.

**Where:** `kule-fe`, branch `feat/passkeys-social-login`.

## Global Constraints

- The browser never receives an API token, link ticket or OAuth state: each lives in an httpOnly cookie (`secure` in production, `path: "/"`).
- Cookie names and lifetimes: `um_oauth` (JSON `{state, provider, intent, next}`, `SameSite=Lax`, 10 min), `um_link` (link ticket, `SameSite=Strict`, 10 min), `um_pk` (passkey `challenge_id` for sign-in, `SameSite=Strict`, 5 min). Existing `um_session` / `um_2fa` handling is reused through `setSessionCookie` / `setChallengeCookie`.
- OAuth callback URL is `${publicOrigin(request)}/api/auth/oauth/${provider}/callback` — never built from `request.url`.
- Every redirect target goes through `safeNext()`.
- Providers come from `GET /auth/providers`; a disabled provider shows no button.
- All copy in both `messages/en.json` and `messages/tr.json`.
- UI follows the design law in the owner's global instructions: real Google and GitHub marks (official SVGs, one size, no tile or box behind them), no pill chips, no glow, buttons do not move on hover, everything centered is verified centered.

## Review Focus

1. Callback reached with no `um_oauth` cookie (cookie blocked, link opened in another browser, user pressed back) → login page with a clear "sign-in was interrupted, try again" message, not a 500. Test in Task 2.
2. User cancels at Google/GitHub (`?error=access_denied`) → back to login, no error toast storm. Test in Task 2.
3. Browser without WebAuthn (or user cancels the passkey prompt) → passkey button hidden / quiet message, password form still usable. Test in Task 4.
4. 423 `confirmation_required` from any settings mutation → the confirmation dialog opens and the mutation retries once after success. Test in Task 5.
5. Invitation link (`/invitations/...` → `/login?next=...`) followed by Google sign-up → ends on the invitation page. Test in Task 2.

---

### Task 1: Shared auth plumbing

**Files:**
- Modify: `src/lib/config.ts` (add `OAUTH_COOKIE = "um_oauth"`, `LINK_COOKIE = "um_link"`, `PASSKEY_COOKIE = "um_pk"`)
- Modify: `src/lib/session-cookies.ts`
- Create: `src/lib/auth-flow.ts`, `src/lib/auth-flow.test.ts`
- Modify: `src/lib/api/types.ts`
- Modify: `package.json` (`@simplewebauthn/browser`)

**Interfaces:**
- Produces:
  - `setOAuthCookie(res, value: OAuthCookie)`, `readOAuthCookie(req): OAuthCookie | null` (rejects malformed JSON), `setLinkCookie(res, ticket)`, `setPasskeyCookie(res, challengeId)`, each with a matching `clear*`.
  - `type OAuthCookie = { state: string; provider: "google" | "github"; intent: "login" | "connect"; next?: string }`
  - `type SignInResult = { result: "authenticated"; token: string; new_user?: boolean } | { result: "two_factor_required"; token: string } | { result: "link_required"; ticket: string; email: string; provider: string; methods: ConfirmMethod[] } | { result: "connected" }`; `type ConfirmMethod = "password" | "passkey" | "totp" | "email_code"`; `type SignInMethods` mirroring backend `GET /auth/sign-in-methods`.
  - `applySignInResult(request, result: SignInResult, next: string): NextResponse` in `auth-flow.ts` — the single place that turns a result into cookies + a redirect: authenticated → session cookie, `new_user` → `/onboarding?next=…` else `next`; two_factor_required → challenge cookie, `/two-factor?next=…`; link_required → link cookie, `/link-account?next=…&provider=…&email=…`.

- [ ] **Step 1: Write failing tests** in `auth-flow.test.ts`: each result branch sets the right cookie name and `Location`; `next="//evil.com"` falls back to `/dashboard`; `readOAuthCookie` on garbage → null.
- [ ] **Step 2: Run** `npx vitest run src/lib/auth-flow.test.ts` — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** test + `npm run typecheck` — PASS.
- [ ] **Step 5: Commit** `feat(auth): add sign-in flow helpers`.

### Task 2: OAuth BFF routes

**Files:**
- Create: `src/app/api/auth/oauth/[provider]/route.ts` (GET: start), `src/app/api/auth/oauth/[provider]/callback/route.ts` (GET)
- Create: `src/app/api/auth/oauth/oauth-routes.test.ts`

**Interfaces:**
- Consumes: Task 1; backend `POST /auth/oauth/{provider}/redirect`, `POST /auth/oauth/{provider}/callback`.
- Produces: `GET /api/auth/oauth/{provider}?next=…&intent=login|connect` → 302 to provider; callback → 302 per `applySignInResult`, or `/settings/security?connected={provider}` for `connected`. Errors → `/login?oauth_error=<code>` (codes: `interrupted`, `cancelled`, `unverified_email`, `already_linked`, `failed`); for `intent=connect` errors go to `/settings/security?oauth_error=<code>`.
- `intent=connect` forwards the session token (default `backend()` behaviour); `intent=login` sends `token: null`.

- [ ] **Step 1: Write failing tests** (mock `backend`): start sets `um_oauth` with the returned state and 302s to the returned URL; unknown provider → 404; callback with matching state posts `{code, state, redirect_uri}` and applies the result; **Review Focus 1:** missing cookie → `/login?oauth_error=interrupted`, backend not called; state mismatch → same; **Review Focus 2:** `?error=access_denied` → `/login?oauth_error=cancelled`; 422 with `errors.email` → `unverified_email`; **Review Focus 5:** `next=/invitations/abc` survives start → callback → `new_user` → `/onboarding?next=%2Finvitations%2Fabc` (and onboarding already honours `next`; if not, add it there in this task); the `um_oauth` cookie is cleared on every callback outcome.
- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat(auth): add oauth routes`.

### Task 3: Account linking page

**Files:**
- Create: `src/app/api/auth/oauth/link/route.ts` (POST), `src/app/api/auth/oauth/link/email-code/route.ts` (POST)
- Create: `src/app/(auth)/link-account/page.tsx`, `src/components/auth/link-account-form.tsx`
- Test: `src/app/api/auth/oauth/link/link-route.test.ts`

**Interfaces:**
- Consumes: `um_link` cookie, backend `POST /auth/oauth/link`, `POST /auth/oauth/link/email-code`, Task 4's `getPasskeyAssertion("/api/auth/passkeys/options")` for the passkey proof (the link route reads `um_pk` and sends `passkey: {challenge_id, credential}`). Build Task 4 first if the passkey proof is done in this task, or add the passkey option to this page at the end of Task 4.
- Produces: page shows "An account with {email} already exists. Confirm it's yours to connect {Provider}." with the methods from the query (password field, "Email me a code", "Use a passkey"); success follows `applySignInResult` (JSON `{redirect}` for the client to navigate). Missing/expired ticket → 419 → page shows "This link expired, sign in again" with a link to `/login`.

- [ ] **Step 1: Write failing tests** for the routes: no cookie → 419; password proof forwarded with the ticket; 401 from backend → 419 and cookie cleared; success → session cookie set, `um_link` cleared, `{redirect}` returned; two_factor_required → challenge cookie + `{redirect: "/two-factor?…"}`.
- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement** routes and page.
- [ ] **Step 4: Run** tests + typecheck — PASS.
- [ ] **Step 5: Commit** `feat(auth): add account linking page`.

### Task 4: Passkey sign-in and the login/register screens

**Files:**
- Create: `src/app/api/auth/passkeys/options/route.ts` (POST), `src/app/api/auth/passkeys/login/route.ts` (POST)
- Create: `src/lib/passkeys.ts`, `src/lib/passkeys.test.ts`
- Create: `src/components/auth/provider-marks.tsx`, `src/components/auth/alternative-sign-in.tsx`
- Modify: `src/components/auth/login-form.tsx`, `src/app/(auth)/login/page.tsx`, `src/app/(auth)/register/page.tsx`

**Interfaces:**
- Produces:
  - `passkeysSupported(): boolean` (checks `browserSupportsWebAuthn()`).
  - `getPasskeyAssertion(optionsPath: string, init?: { conditional?: boolean; signal?: AbortSignal }): Promise<{ challenge_id?: string; credential: unknown } | null>` — null when the user cancels (`NotAllowedError`, `AbortError`); other errors throw.
  - `challenge_id` is returned to the browser only by the authenticated `/api/backend/auth/passkeys/assertion-options` (confirmation, bound to the user); the public sign-in path keeps it in `um_pk` and returns none.
  - `/api/auth/passkeys/options` → `{options}` and sets `um_pk`; `/api/auth/passkeys/login` `{credential}` reads `um_pk`, forwards, sets session cookie, returns `{redirect}`.
  - `<GoogleMark />`, `<GithubMark />` (official SVG paths, `aria-hidden`, 18px), `<AlternativeSignIn providers next />` (provider links to `/api/auth/oauth/{p}?next=…`, plus "Sign in with a passkey" when supported).
  - Login form: e-mail input gets `autoComplete="username webauthn"` and starts a conditional passkey request on mount (aborted on unmount/submit). `?oauth_error=` shows the translated message.

- [ ] **Step 1: Write failing tests** for `passkeys.ts` (mock `@simplewebauthn/browser`): cancel → null; **Review Focus 3:** `passkeysSupported()` false → `AlternativeSignIn` renders no passkey button (component test with `@testing-library/react` if present, else unit-test the visibility helper); route tests: login without `um_pk` → 419; success sets session and clears `um_pk`.
- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement**; providers list fetched server-side in the page with `backend("/auth/providers", { token: null })`, empty list on failure.
- [ ] **Step 4: Run** tests, typecheck, lint; then `npm run dev` against a local API and click through: Google button reaches the consent screen, passkey button opens the browser prompt, cancel leaves the form usable. Check the marks are vertically centered with the label at 100% and 200% zoom.
- [ ] **Step 5: Commit** `feat(auth): add social and passkey sign-in to login`.

### Task 5: Identity confirmation dialog

**Files:**
- Create: `src/components/auth/confirm-identity-dialog.tsx`, `src/hooks/use-confirmed-mutation.ts`, `src/hooks/use-confirmed-mutation.test.ts`

**Interfaces:**
- Consumes: `GET /auth/confirm/methods`, `POST /auth/confirm/email-code`, `POST /auth/confirm`, `getPasskeyAssertion("/api/backend/auth/passkeys/assertion-options")`.
- Produces: `useConfirmedMutation(options)` — same API as `useMutation`; when the mutation fails with status 423 and `data.confirmation_required`, opens `<ConfirmIdentityDialog>` and retries once after it resolves; dialog cancel rejects with the original error. The dialog shows only the returned methods, password first, then passkey, TOTP, e-mail code.

- [ ] **Step 1: Write failing tests** — **Review Focus 4:** 423 → dialog requested → resolve → mutation function called exactly twice and resolves; cancel → rejects; non-423 error passes through without dialog.
- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat(auth): add identity confirmation dialog`.

### Task 6: Sign-in methods in security settings

**Files:**
- Create: `src/components/settings/sign-in-methods.tsx`
- Modify: `src/components/settings/security-settings.tsx`, `src/components/settings/privacy-settings.tsx`

**Interfaces:**
- Consumes: `GET /auth/sign-in-methods`, passkey endpoints (`registration-options`, `POST /auth/passkeys`, `PATCH`, `DELETE`), `DELETE /auth/oauth/{provider}`, `/api/auth/oauth/{provider}?intent=connect&next=/settings/security`, `useConfirmedMutation`, `startRegistration` from `@simplewebauthn/browser`.
- Produces: one section listing, as rows with real type hierarchy (no chips): Password (Set / Change), each passkey (name editable inline, last used, Remove), Google and GitHub (connected address + Disconnect, or Connect). Remove/Disconnect is disabled with an inline explanation when it is the last method. Unverified e-mail: Add passkey / Connect / Enable 2FA show "Verify your e-mail first" with the existing resend button.
- Existing forms: e-mail change, password change, 2FA disable and GDPR delete stop asking for the current password when `has_password` is false and use `useConfirmedMutation`; when a password exists they keep the current field (no behaviour change).

- [ ] **Step 1:** Implement; add component tests only for the last-method rule and the password-less variant of the change-password form (renders "Set a password", no current-password field).
- [ ] **Step 2: Run** `npm test`, `npm run typecheck`, `npm run lint` — PASS.
- [ ] **Step 3:** Manual pass in the browser with a password-less user (created via Google): set a password, add a passkey, rename it, connect GitHub, disconnect Google, try removing the last method. Each sensitive step shows the confirmation dialog once per 10 minutes.
- [ ] **Step 4: Commit** `feat(settings): add sign-in methods`.

### Task 7: Copy, polish and PR

**Files:**
- Modify: `messages/en.json`, `messages/tr.json`, `CHANGELOG.md`

- [ ] **Step 1:** Add every new key to both locales (a script comparing key sets of the two files must print nothing).
- [ ] **Step 2:** Re-read the design law from the owner's global instructions point by point against the new screens (login, register, link-account, confirmation dialog, settings section); fix what falls short; screenshot each at desktop and mobile width.
- [ ] **Step 3:** `npm test && npm run typecheck && npm run lint && npm run build` — PASS.
- [ ] **Step 4:** Commit, push, open PR with screenshots. Note in the body that it needs the `kule` PR deployed first. Ask the owner before merging.
