# Open-sourcing Kule Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make `kule` and `kule-fe` safe to publish under AGPL-3.0 and runnable on someone else's server with one `docker compose up`, without changing kule.watch production behaviour.

**Architecture:** A `KULE_SELF_HOSTED` switch in both apps. In the API it puts every new organization on a seeded, generous `self-hosted` plan through the existing `AssignFreePlan` path. In the web app it hides billing and the marketing site. A `deploy/selfhost/` stack, derived from `deploy/compose.prod.yaml`, runs the published images. Licensing, docs and CI hardening ship around it. Every switch defaults to today's hosted behaviour.

**Tech Stack:** Laravel 12 / Pest 4 / PostgreSQL (`kule`), Next.js / Vitest (`kule-fe`), Docker Compose, Caddy 2, GitHub Actions, GHCR.

**Spec:** `docs/superpowers/specs/2026-12-21-open-source-kule-design.md`

**Spec amendment (needs Onur's OK):** spec §3 says self-host runs with billing off. `BILLING_PAID_PLANS_ENABLED=false` only marks paid plans "coming soon"; organizations would stay on the Free limits (3 monitors, 7-day retention). This plan adds the `self-hosted` plan (Task 2) so a self-hosted instance is not capped.

## Global Constraints

- Work happens on branches; nothing is pushed to `main` in either repo without Onur's explicit approval. A push to `main` deploys to production.
- Hosted kule.watch must behave exactly as today when the new env vars are unset (`KULE_SELF_HOSTED` defaults to `false`).
- License: `AGPL-3.0-only` in both repos. The boilerplate's MIT notice ("Copyright (c) 2025 Onur Kacmaz and contributors") is kept.
- Images: `ghcr.io/onurkacmaz/kule-api`, `ghcr.io/onurkacmaz/kule-web`, `ghcr.io/onurkacmaz/kule-browser-runner`.
- If Task 1 finds a live secret: rotate it first. Rewriting history needs Onur's decision; stop and report.
- Backend tests: `php -d memory_limit=1G vendor/bin/pest`. Frontend gate before any push: `npm run lint && npm run typecheck && npm test && npx prettier --check .`.
- Commit messages in English.

## Review Focus

1. **Hosted orgs untouched:** with `KULE_SELF_HOSTED` unset, a new organization still gets the `free` plan even if a `self-hosted` plan row exists in the DB (the row is price 0 and would otherwise match `freePlanId()`). Test in Task 2.
2. **Re-running init:** the self-host `init` service runs on every `docker compose up`. Seeders must not duplicate plans or roles. Test in Task 2 (seed twice, counts unchanged); verified again in Task 5.
3. **First user without mail:** a self-hoster with no SMTP can still register and log in (`MAIL_MAILER=log`). Verified by hand in Task 5. If sign-up blocks on email verification, document how to verify from the log in `SELF_HOSTING.md`.
4. **Switching an existing instance:** an organization created before `KULE_SELF_HOSTED=true` stays on `free`. `SELF_HOSTING.md` documents the existing `GrantPlanCommand` (Task 7).
5. **`SITE_URL` with port or IP** (`http://192.168.1.5:8080`): the host used in EHLO, the iCal UID and the feed tag must be the bare host, with no scheme or port. Test in Task 3.

---

### Task 1: Secret and sensitive-content audit (gate)

**Files:**
- Create (not committed): `/private/tmp/claude-502/s/038726490484/scratchpad/audit/` reports
- Modify or move: files under `kule/deploy/` only if they leak something

- [ ] **Step 1: Scan full history of both repos**

Run (per repo, from its root):
`docker run --rm -v "$PWD:/repo" zricethezav/gitleaks:latest git /repo --log-opts="--all" --report-format json --report-path /repo/../gitleaks-<repo>.json`
Move the reports into the scratchpad audit folder. Expected: exit 0 and `[]`, or a list to triage.

- [ ] **Step 2: Triage each finding**

Classify each as a false positive (test fixture, i18n key, example value) or a real secret. Real secret means: rotate it at the provider and note the date. Write the result to `audit/findings.md`.

- [ ] **Step 3: Review prod ops files by hand**

Read `deploy/CUTOVER.md`, `Caddyfile`, `server-setup.sh`, `install-browser-runner-firewall.sh`, `backup.sh`, `restore-test.sh`, `cron.d/*`, and `docs/*.md`. Look for server IPs, SSH users and hostnames other than kule.watch subdomains, internal URLs and personal data. Also grep history for the VPS IP: `git log --all -p | grep -c <ip>`.

- [ ] **Step 4: Report to Onur and stop if needed**

If there is no real finding, continue. If a finding cannot be neutralised by rotation, stop and ask before going further.

### Task 2: Self-hosted plan (kule)

**Files:**
- Modify: `config/billing.php` (add `'self_hosted' => (bool) env('KULE_SELF_HOSTED', false)`)
- Modify: `.env.example` (document `KULE_SELF_HOSTED=false`)
- Modify: `database/seeders/PlanSeeder.php` (add a `self-hosted` plan entry only when `config('billing.self_hosted')`)
- Modify: `src/Features/Monitoring/Config/monitoring.php` (`plans['self-hosted']`)
- Modify: `src/Features/Subscription/Subscribe/Application/AssignFreePlan.php` (`freePlanId()`)
- Test: `src/Features/Subscription/Subscribe/Tests/Feature/AssignFreePlanTest.php`, `src/Features/Monitoring/Shared/Tests/...` (next to existing MonitoringLimits tests, or a new `SelfHostedPlanTest.php` there)

**Interfaces:**
- Produces: env `KULE_SELF_HOSTED`; plan slug `self-hosted`; `AssignFreePlan::freePlanId(): ?string` returns the `self-hosted` plan's id when self-hosted, else the existing price-0 plan, never the `self-hosted` one.

Plan values:
- PlanSeeder row: name `Self-hosted`, description `Everything, on your own server.`, price 0, `PlanInterval::MONTHLY`, trial 0, all provider ids null.
- Boilerplate limits: `users => -1, projects => -1, api_calls => -1, requests_per_minute => -1`.
- Monitoring limits: `monitors => -1, browser_monitors => -1, status_pages => -1, min_interval_seconds => 30, check_retention_days => 365, notification_channels => -1`.
- Monitoring features: the same list as `pro-monthly`.

- [ ] **Step 1: Write failing tests**

```php
it('puts a new organization on the self-hosted plan when self-hosted', function () {
    config(['billing.self_hosted' => true]);
    $this->seed(DatabaseSeeder::class);
    $org = /* create via existing org factory/helper */;
    expect($org->activeSubscription()->plan->slug)->toBe('self-hosted');
});

it('keeps the free plan for new organizations when not self-hosted, even if a self-hosted plan exists', function () {
    config(['billing.self_hosted' => true]);
    $this->seed(DatabaseSeeder::class);
    config(['billing.self_hosted' => false]);
    $org = /* create */;
    expect($org->activeSubscription()->plan->slug)->toBe('free');
});

it('does not seed the self-hosted plan by default', function () {
    $this->seed(DatabaseSeeder::class);
    expect(Plan::where('slug', 'self-hosted')->exists())->toBeFalse();
});

it('seeding twice creates no duplicate plans or roles', function () {
    config(['billing.self_hosted' => true]);
    $this->seed(DatabaseSeeder::class);
    [$plans, $roles] = [Plan::count(), Role::count()];
    $this->seed(DatabaseSeeder::class);
    expect([Plan::count(), Role::count()])->toBe([$plans, $roles]);
});

it('gives a self-hosted organization unlimited monitors and pro features', function () {
    // org on self-hosted plan
    $limits = new MonitoringLimits($org);
    expect($limits->limit('monitors'))->toBe(-1)
        ->and($limits->minIntervalSeconds())->toBe(30)
        ->and($limits->checkRetentionDays())->toBe(365)
        ->and($limits->hasFeature('browser-checks'))->toBeTrue();
});
```

Use the org-creation helper the existing `AssignFreePlanTest` uses. Confirm that the API's plan-based rate limiter treats `requests_per_minute => -1` as unlimited (`RateLimiter::isUnlimited`). If it does not, add that case and a test.

- [ ] **Step 2: Run and see them fail** — `php -d memory_limit=1G vendor/bin/pest --filter="self-hosted|self hosted|seeding twice"`. Expected: FAIL.
- [ ] **Step 3: Implement** the config key, the seeder entry, the monitoring catalogue and the `freePlanId()` change (filter by `slug = 'self-hosted'` when self-hosted; otherwise exclude that slug).
- [ ] **Step 4: Full suite passes** — `php -d memory_limit=1G vendor/bin/pest`. Expected: all green, including the existing Billing tests.
- [ ] **Step 5: Commit** — `git commit -m "Add a self-hosted plan behind KULE_SELF_HOSTED"`

### Task 3: Instance host instead of kule.watch (kule)

**Files:**
- Modify: `src/Features/Site/Config/site.php` (add `'host'`, derived from `url`)
- Modify: `src/Features/Monitoring/Shared/Support/NetworkProbe.php` (two `EHLO kule.watch` lines)
- Modify: `src/Features/Monitoring/GetOnCallScheduleIcal/Application/GetOnCallScheduleIcalHandler.php` (`@kule.watch` UID)
- Modify: `src/Features/StatusPage/GetStatusPageFeed/Application/GetStatusPageFeedHandler.php` (`tag:kule.watch,2026:`)
- Test: the existing tests of those three handlers; add cases

**Interfaces:**
- Produces: `config('site.host')`, a bare host string such as `kule.watch` or `192.168.1.5`, computed once in config from `parse_url(url, PHP_URL_HOST)` with fallback `kule.watch`.

- [ ] **Step 1: Failing tests:** with `site.host` = `status.example.org`, the iCal UID ends with `@status.example.org`, and the feed id starts with `tag:status.example.org,2026:`. With `SITE_URL=http://192.168.1.5:8080`, `config('site.host')` is `192.168.1.5`. With the env unset, the host is `kule.watch` and the existing assertions stay unchanged.
- [ ] **Step 2: Run, expect FAIL.**
- [ ] **Step 3: Implement.** The three call sites read `config('site.host')`. Leave `monitoring.user_agent`, `WEBPUSH_SUBJECT` and `MCP_SERVER_ORIGIN` as they are: they are already env-driven. Document them in Task 5's `.env.example` instead.
- [ ] **Step 4: Full suite green.**
- [ ] **Step 5: Commit** — `git commit -m "Use the instance host instead of kule.watch in EHLO, iCal and feeds"`

### Task 4: Self-host mode in the web app (kule-fe)

**Files:**
- Create: `src/lib/self-hosted.ts` exporting `isSelfHosted(): boolean` (server-only, reads `process.env.KULE_SELF_HOSTED === "true"` at runtime, never `NEXT_PUBLIC_`)
- Modify: `src/app/(marketing)/layout.tsx` (redirect to `/login` when self-hosted)
- Modify: billing entry points `src/components/billing/billing-settings.tsx`, `plans-view.tsx`, and the nav item that links to billing (hidden when self-hosted)
- Modify: `src/lib/mcp-consent.ts` (`MCP_ORIGIN` from `process.env.MCP_SERVER_ORIGIN`, default `https://mcp.kule.watch`)
- Modify: `.env.example`
- Test: `src/lib/self-hosted.test.ts`, plus tests beside the changed components

**Interfaces:**
- Produces: `isSelfHosted(): boolean`; env `KULE_SELF_HOSTED`.

- [ ] **Step 1: Failing tests:**
  - `isSelfHosted()` is true only for `"true"`.
  - With the flag set, the marketing layout calls `redirect("/login")`.
  - The billing nav item is absent.
  - Without the flag, the current output is unchanged.
- [ ] **Step 2: Run** `npx vitest run src/lib/self-hosted.test.ts ...`, expect FAIL.
- [ ] **Step 3: Implement.** The flag must reach client components as a prop from a server component, because it is runtime env, not build-time.
- [ ] **Step 4: Full FE gate green** (Global Constraints).
- [ ] **Step 5: Commit** — `git commit -m "Add a self-hosted mode that hides billing and the marketing site"`

### Task 5: Self-host stack (kule)

**Files:**
- Create: `deploy/selfhost/compose.yaml`
- Create: `deploy/selfhost/Caddyfile`
- Create: `deploy/selfhost/.env.example`

**Interfaces:**
- Consumes: `KULE_SELF_HOSTED` (Tasks 2 and 4), `SITE_URL`/`site.host` (Task 3).
- Produces: `KULE_VERSION` image tag variable (Task 8 publishes the tags).

Decisions:
- Services: same as `compose.prod.yaml` (caddy, app, queue, scheduler, web, postgres; `queue-browser` and `browser-runner` under profile `browser`), plus a one-shot `init` service (`php artisan migrate --force && php artisan db:seed --force`). `app`, `queue` and `scheduler` use `depends_on: init: condition: service_completed_successfully`.
- Images `ghcr.io/onurkacmaz/kule-{api,web,browser-runner}:${KULE_VERSION:-latest}`.
- Caddyfile: one site block for `{$KULE_DOMAIN}` with automatic HTTPS, `/api/*` to the API (reuse the prod `api_php` snippet), everything else to `web:3000`. No Cloudflare/TLS-ALPN tweak, no on-demand TLS, and the trusted proxy limited to the fixed web container IP as in prod.
- `.env.example` required block: `KULE_DOMAIN`, `APP_KEY`, `DB_PASSWORD`, `ACME_EMAIL`, `KULE_SELF_HOSTED=true`, `BILLING_PAID_PLANS_ENABLED=false`, `MAIL_MAILER=log`. Commented optional blocks: SMTP, AI summaries, web push, social login, `MONITORING_USER_AGENT`, `MCP_SERVER_ORIGIN`.

- [ ] **Step 1: Build images locally** (GHCR is still private): `docker build -t kule-api:local .` in `kule`, `docker build -t kule-web:local .` in `kule-fe`.
- [ ] **Step 2: Bring the stack up** with `KULE_DOMAIN=localhost` and the images overridden to the local tags: `docker compose -f deploy/selfhost/compose.yaml --env-file deploy/selfhost/.env up -d`. Expected: `init` exits 0 and all services are healthy.
- [ ] **Step 3: Smoke test in a browser at https://localhost:**
  - Register a user. With no SMTP, login is possible, or the verify link is in the `app` log.
  - The organization's plan is `Self-hosted`.
  - Create an HTTP monitor and see its first check.
  - There is no billing link, and `/` redirects to `/login`.
- [ ] **Step 3b: Optional services unset (spec §5)** — open the dashboard, organization settings, notification channels, profile/security and status page pages; `docker compose logs app web | grep -i -E "exception|error"` shows nothing caused by missing Stripe/Paddle/Polar, web push, social login or AI keys. Fix any that error by hiding the option when its config is empty, with a test in the owning feature.
- [ ] **Step 4: Re-run `up -d`**, then check that the plan and role counts are unchanged (`docker compose exec postgres psql ... -c "select count(*) from plans"`).
- [ ] **Step 5: Commit** — `git commit -m "Add a self-host compose stack"`

### Task 6: License change (both repos)

**Files:**
- `kule`: replace `LICENSE` with the AGPL-3.0 text. Create `LICENSES/MIT-laravel-saas-boilerplate.txt` (current MIT text, verbatim) and `NOTICE` (Kule is AGPL-3.0-only; the parts derived from laravel-saas-boilerplate are also available under MIT, see `LICENSES/`). Set `"license": "AGPL-3.0-only"` in `composer.json` and `package.json`.
- `kule-fe`: create `LICENSE` (AGPL-3.0) and set `"license": "AGPL-3.0-only"` in `package.json`.

- [ ] **Step 1:** Fetch the canonical AGPL-3.0 text from https://www.gnu.org/licenses/agpl-3.0.txt.
- [ ] **Step 2: Verify:** `composer validate --no-check-publish` passes; `npm pkg get license` prints `"AGPL-3.0-only"` in both repos; the README license badge reads AGPL-3.0.
- [ ] **Step 3: Commit** in each repo — `git commit -m "Relicense under AGPL-3.0, keep the boilerplate's MIT notice"`

### Task 7: Front door docs (both repos)

**Files:**
- Rewrite: `kule/README.md`. Order: one-line pitch, screenshot, what it monitors, self-host quickstart (3 commands), hosted kule.watch link, docs links, license, credit to laravel-saas-boilerplate. Move the boilerplate reference material to `docs/BOILERPLATE.md`.
- Create: `kule/docs/SELF_HOSTING.md`. Cover requirements, quickstart, env reference (copied from `deploy/selfhost/.env.example`), the browser profile and its firewall caveat (`deploy/install-browser-runner-firewall.sh`), upgrading (change `KULE_VERSION`, run `up -d`), backup/restore (`deploy/backup.sh`, `restore-test.sh`), moving an existing org to the self-hosted plan (`GrantPlanCommand`), and verifying a user without SMTP.
- Review: `CONTRIBUTING.md`, `SECURITY.md` (point to GitHub private vulnerability reporting), `CODE_OF_CONDUCT.md`.
- Create: `kule/.github/ISSUE_TEMPLATE/bug_report.yml`, `feature_request.yml`, `config.yml` (blank issues off).
- Rewrite: `kule-fe/README.md`. Say it is the web app of Kule, and send issues and self-hosting questions to `onurkacmaz/kule`.

- [ ] **Step 1:** Write the docs. Follow every command in the quickstart on a clean checkout, using the Task 5 local images.
- [ ] **Step 2: Commit** — `git commit -m "Rewrite the README for Kule and add a self-hosting guide"`

### Task 8: CI for public repos and image tags (both repos)

**Files:**
- Modify: `kule/.github/workflows/ci.yml`, `kule/.github/workflows/browser-runner.yml`, `kule-fe/.github/workflows/ci.yml`

- [ ] **Step 1:** Add `github.repository == 'onurkacmaz/kule'` (or `kule-fe`) to the `deploy-vps` job's `if:`, so forks never try to deploy. Keep the existing `refs/heads/main` condition.
- [ ] **Step 2:** On `push` of tags `v*`, build and push `:vX.Y.Z` tags of the images. Do not deploy on tags.
- [ ] **Step 3:** Confirm that no `pull_request_target` trigger exists and that PR jobs reference no secrets beyond `GITHUB_TOKEN`.
- [ ] **Step 4: Verify** with `actionlint` (via `docker run --rm -v "$PWD:/repo" -w /repo rhysd/actionlint:latest`). Expected: no errors.
- [ ] **Step 5: Commit** — `git commit -m "Guard the deploy job to the upstream repo and publish versioned images"`

### Task 9: Release and go public (Onur)

- [ ] Before merging `kule`: confirm production `FRONTEND_URL` is exactly `https://kule.watch`, or set `SITE_URL=https://kule.watch` in `/opt/kule/.env`. `site.host` comes from it; any other host changes existing iCal UIDs and feed ids.
- [ ] Open PRs per repo. Merge to `main` one repo at a time with Onur's approval, waiting for each prod deploy to finish. Confirm kule.watch is unchanged: a new sign-up still lands on `Free`.
- [ ] Tag `v1.0.0` in `kule` and `kule-fe`, and check that the versioned images appear in GHCR.
- [ ] GitHub → Packages: set `kule-api`, `kule-web` and `kule-browser-runner` to public.
- [ ] From a machine with no GHCR login, run the README quickstart with `KULE_VERSION=v1.0.0`.
- [ ] Turn on private vulnerability reporting, then switch both repos to public.
