# Open-sourcing Kule — design

Date: 2026-12-21
Repos: `onurkacmaz/kule` (Laravel API, workers, browser runner), `onurkacmaz/kule-fe` (Next.js web)

## Intent

Kule is live at kule.watch as a paid, hosted uptime monitoring product, but nobody signs up
and nobody subscribes. The goal of opening the source is **visibility** and offering Kule as a
**self-hostable alternative** (in the space of Uptime Kuma / Better Stack-style tools). The
hosted kule.watch keeps running as the "don't want to run it yourself" option.

Success: someone who has never heard of Kule can land on the GitHub repo, understand what it
is in one screen, and have a working instance on their own server with one `docker compose up`,
without any payment provider keys.

## Goals

- Both repos public under **AGPL-3.0**, with their full git history.
- `onurkacmaz/kule` is the front door: README, self-host guide, issues.
- One-command self-host using published, public container images.
- Self-host runs with billing off and no third-party keys required.
- Nothing secret or infrastructure-sensitive is exposed, in the tree or in history.
- kule.watch production keeps deploying and running exactly as today.

## Non-goals

- Merging the two repos into a monorepo (possible later, separate project).
- Open-core split / closed paid features.
- Kubernetes / Helm charts, one-click cloud installers.
- A launch campaign (Show HN, Product Hunt, etc.) — separate decision after the repos are ready.

## Anti-goals (failure even if "done")

- A secret or the prod server's details end up public.
- Self-host only works if you have Stripe/Paddle/Polar, push, or social-login credentials.
- A push to `main` during this work triggers an unintended prod deploy or breaks prod.
- The repo still reads as "SaaS Boilerplate" first, so visitors don't understand what Kule is.

## Constraints

- Backend CI deploys to prod on push to `main`. All work happens on branches; merges to `main`
  only with Onur's explicit approval, spaced apart (see backend CI notes).
- The backend is built on the MIT-licensed `laravel-saas-boilerplate`. Relicensing Kule as
  AGPL is allowed; the boilerplate's MIT copyright notice must be kept.
- Images are already built to GHCR: `ghcr.io/onurkacmaz/kule-api`, `kule-web`,
  `kule-browser-runner`. They are currently private and must be made public.
- `deploy/compose.prod.yaml` already describes the full stack (caddy, app, queue,
  queue-browser, scheduler, browser-runner, web, postgres) — the self-host stack derives from it.
- Deploy does not run seeders; a fresh self-host install must (plans, permissions, roles).

## Approaches considered

| | Approach | Trade-off |
|---|---|---|
| **A (chosen)** | Two repos go public with full history after a secret scan; `kule` hosts a compose file that pulls the `kule-web` image | Least work, CI/deploy untouched, a ~580-commit history shows a living project; stars split across two repos; all history becomes public |
| B | Fresh public repos with a single initial commit, private ones archived | Removes history risk entirely; project looks new/empty and two copies must be kept in sync |
| C | Single monorepo | Simplest self-host and one star counter; CI and prod deploy must be rebuilt, risky because `main` auto-deploys |

Licensing model chosen: fully open, AGPL-3.0, hosted kule.watch continues (over open-core or
dropping the hosted service), because there is no revenue to protect today and AGPL stops
someone from running a closed hosted fork.

## Work

### 1. History and content audit (blocks everything else)

- Run gitleaks (or trufflehog) over the **full history of both repos**, all branches.
- Manually review `kule/deploy/` (`CUTOVER.md`, `Caddyfile`, `server-setup.sh`,
  `install-browser-runner-firewall.sh`, `backup.sh`, `cron.d`) and docs for server IPs,
  hostnames, SSH users, internal URLs.
- Anything found: **rotate the secret first**. Rewrite history only if a finding cannot be
  made harmless by rotation; if a rewrite is needed, stop and bring it back to Onur.
- Prod-specific ops files that leak nothing may stay (they double as a real-world example);
  ones that describe the private server move to a private location.

### 2. Licensing

- `kule/LICENSE` → AGPL-3.0. Keep the boilerplate's MIT text as
  `LICENSES/MIT-laravel-saas-boilerplate.txt` with a short `NOTICE` explaining which code it covers.
- `kule-fe/LICENSE` → AGPL-3.0.
- `license` fields in `composer.json` / `package.json` updated.

### 3. Self-host stack

- `deploy/selfhost/compose.yaml` derived from `compose.prod.yaml`, pulling public GHCR images
  pinned to a version tag (not only `latest`).
- `deploy/selfhost/.env.example`: `BILLING_PAID_PLANS_ENABLED=false`, only required values
  uncommented (domain, app key, DB password, mail).
- Caddy issues TLS for the user's own domain.
- First-run path: migrations **and seeders** run automatically (or via one documented command);
  the first registered user creates their organization as usual.
- `browser-runner` (browser checks) is optional, behind a compose profile, with the firewall
  caveat documented.
- `docs/SELF_HOSTING.md`: requirements, quickstart, upgrade, backup/restore (reuse `backup.sh`).

### 4. Remove hard-coded kule.watch

- ~21 files in `kule-fe/src` and ~20 in `kule/app|src|config` mention `kule.watch`.
- Functional uses (app URL, inbound email/heartbeat domains, status page CNAME targets, links in
  emails) become config/env driven. Marketing copy may keep the name.

### 5. Graceful degradation without hosted-only services

When unconfigured, these must hide or no-op instead of erroring: billing (Stripe/Paddle/Polar),
push notifications, social login/passkey providers if they need keys, any analytics, SMS/voice
channels that need provider credentials.

### 6. Front door

- `kule/README.md` rewritten Kule-first: one-line pitch, screenshot, feature list,
  self-host quickstart, link to hosted kule.watch, credit to the boilerplate.
- `CONTRIBUTING.md`, `SECURITY.md` (private reporting address), `CODE_OF_CONDUCT.md` reviewed for Kule.
- Issue templates (bug, feature), `kule-fe/README.md` points to `kule` for issues and self-host.

### 7. CI for public repos

- Deploy job runs only on push to `main` in the upstream repo; fork PRs never receive secrets.
- Make the three GHCR packages public; publish version tags on release.

### 8. Go public (Onur's action, last)

Switch both repos to public, only after steps 1–7 are merged and verified.

## Calls made by Claude (check these)

- Both repos AGPL-3.0, including the frontend.
- Prod ops files stay public unless the audit finds them sensitive.
- Browser runner is optional in self-host.
- Self-host uses normal sign-up; no special "admin" bootstrap.
- Hosted kule.watch pricing is unchanged by this work.

## Left to the builder

Exact compose layout, which `kule.watch` references are functional vs. copy, wording of
README and templates, how seeders are triggered on first run.
