# Browser (Playwright) Checks Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A monitor type `browser` loads a real page in headless Chromium and runs a short list of declarative steps (go to, click, fill, expect text), reporting load time and the failing step with a screenshot.

**Architecture:** Chromium never runs inside the Laravel app. A separate container, `kule-browser-runner` (Node + Playwright, its own small repo folder `kule/browser-runner/`), exposes one authenticated endpoint `POST /run`. Laravel's `BrowserRunnerClient` posts the steps, the runner executes them in a fresh, network-restricted browser context and returns JSON plus a screenshot. Checks are queued on a dedicated `checks-browser` queue so slow browser checks never delay HTTP checks.

**Tech Stack:** Node 22, Playwright, Docker; Laravel HTTP client; Kule's existing Hetzner deploy (see `docs/superpowers/plans/2026-11-20-hetzner-migration.md` for how services are deployed).

**Spec:** `docs/superpowers/specs/2026-11-27-feature-roadmap-design.md` (item 2)

## Global Constraints

- Pro feature `browser-checks`; add to both Pro plans. Minimum interval 300 s regardless of plan; max 3 browser monitors on Pro (new limit `browser_monitors`, add to the `defaults` and `plans` in `Config/monitoring.php`).
- Disabled when `BROWSER_RUNNER_URL` is empty: type hidden (like `ping_available` for ping, expose `browser_available` in monitoring usage).
- Customers send declarative steps only: `goto`, `click`, `fill`, `press`, `wait_for_text`, `expect_text`, `expect_url`, max 15 steps. No custom JavaScript, ever.
- SSRF: the runner blocks requests to private, loopback, link-local and metadata ranges at the network layer (Playwright route interception plus a resolver check on every request, redirects and subresources included) AND runs in a container with no route to internal networks (Docker network with egress rules). Both layers are required.
- Runner auth: shared bearer token `BROWSER_RUNNER_TOKEN`, compared in constant time. Runner has no public port: reachable from the Laravel network only.
- Hard limits in the runner: 60 s total, 512 MB per context, one context per request, destroyed after; downloads and file chooser disabled; `fill` values that are secrets are passed as `secret: true` (never echoed in results).
- Screenshots: PNG, max 200 KB, stored only for failed checks, kept for the plan's check retention, never publicly served (signed URL on the authenticated API only).

## Review Focus

- Page that never settles (long polling): `goto` waits for `domcontentloaded`, not `networkidle`; step timeout 15 s.
- Runner crash or restart mid-check: Laravel records DOWN only after a second attempt from the runner is also unreachable; "runner unreachable" must not look like the customer's site being down (status `unknown`, no customer alert, ops alert instead).
- Page that opens a popup, a new tab or a download: ignored or blocked, check continues.
- `fill` with a secret: value absent from stored steps output, logs and the failure screenshot (mask the input before the screenshot).
- Redirect to `http://169.254.169.254` or a hostname resolving to a private address: blocked and reported as a failed step.

---

### Task 1: Runner service

**Files:**
- Create: `kule/browser-runner/package.json`, `src/server.ts`, `src/runSteps.ts`, `src/netGuard.ts`, `Dockerfile`, `test/runSteps.test.ts`, `test/netGuard.test.ts`

**Interfaces:**
- Produces: `POST /run` with `{ steps: Step[], timeoutMs: number }` returns `{ ok: boolean, totalMs: number, steps: [{name, ok, ms, error?}], failedStep?: number, screenshot?: base64 }`; `netGuard.isBlockedAddress(ip: string): boolean`; `Step` is a discriminated union on `type` for the seven step types in Global Constraints.

- [ ] **Step 1: Write failing tests**: `netGuard` blocks `127.0.0.1`, `10.0.0.5`, `169.254.169.254`, `::1`, `fd00::1`; `runSteps` against a local fixture HTTP server: passing flow ok; `expect_text` miss fails with the step index and a screenshot; secret fill absent from output; blocked URL fails the step.
- [ ] **Step 2: Run** `npm test` inside `kule/browser-runner`. Expected: FAIL.
- [ ] **Step 3: Implement** with Playwright, `page.route('**/*')` interception resolving DNS and applying `netGuard`, per-step timeout, context disposal in `finally`.
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: add browser runner service`

### Task 2: Runner client and probe

**Files:**
- Create: `src/Features/Monitoring/Shared/Support/BrowserRunnerClient.php`
- Modify: `Shared/Enums/MonitorType.php` (`BROWSER = 'browser'`), `Shared/Support/MonitorProbe.php`, `Config/monitoring.php` (`browser.url`, `browser.token`)
- Test: `Shared/Tests/Feature/BrowserProbeTest.php`

**Interfaces:**
- Produces: `BrowserRunnerClient::run(array $steps, int $timeoutMs): BrowserRunResult` (`ok`, `totalMs`, `steps`, `failedStep`, `screenshot` as `?string` bytes, `unreachable` bool); `MonitorProbe::probe` maps `ok` to `CheckResult::up(null, totalMs)`, a failed step to `CheckResult::down("Step 3 \"Click Pay\": ...")`, and `unreachable` to a new `CheckStatus` handling decided in Task 3.

- [ ] **Step 1: Write failing tests** with `Http::fake`: success, failed step message, runner 500, runner timeout, bearer header sent, `Http::assertNothingSent` when the URL is empty.
- [ ] **Step 2: Run** `php artisan test --filter=BrowserProbeTest` Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: probe pages through the browser runner`

### Task 3: Unknown state, queue and plan gates

**Files:**
- Modify: `Shared/Enums/CheckStatus.php` (reuse existing statuses if an `UNKNOWN` equivalent exists; else add it and handle in `MonitorStatusRecorder` as "record the check, change nothing, raise no alert"), `Shared/Jobs/CheckMonitorJob.php` (route `BROWSER` to queue `checks-browser`), `Shared/Support/MonitorRules.php` (steps rules, 300 s floor), `Shared/Support/MonitoringLimits.php` (`browser_monitors`), `Shared/Support/PlanReconciler.php`
- Create: migration `2026_11_27_000006_add_browser_steps_and_screenshots.php` (`monitors.browser_steps` encrypted JSON, `monitor_checks.screenshot_path` string nullable)
- Test: `Shared/Tests/Feature/BrowserMonitorRulesTest.php`, `MonitorStatusRecorderTest.php` additions

**Interfaces:**
- Consumes: `BrowserRunResult::unreachable`. Produces: recorder rule "unreachable runner never opens an incident"; validation of the seven step types.

- [ ] **Step 1: Write failing tests**: free plan 403; fourth browser monitor on Pro refused; interval under 300 rejected; `eval`-like unknown step type rejected; unreachable runner leaves the monitor's status and incident state untouched; downgrade pauses browser monitors.
- [ ] **Step 2: Run** the new classes. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the new classes plus `MonitorStatusRecorderTest`. Expected: PASS.
- [ ] **Step 5: Commit** `feat: add browser monitor type with plan limits`

### Task 4: Screenshot storage and API

**Files:**
- Modify: `Shared/Resources/MonitorCheckResource.php`, check pruning in `Shared/Commands/PruneMonitorChecks.php` (delete files with their rows)
- Create: `src/Features/Monitoring/GetCheckScreenshot/` slice
- Test: `.../Tests/Feature/GetCheckScreenshotTest.php`

**Interfaces:**
- Produces: `GET api/v1/monitors/{monitor}/checks/{check}/screenshot` (authenticated, tenant-scoped) streaming the PNG; `MonitorCheckResource` exposes `has_screenshot: bool`. Storage disk `local` private, path `screenshots/{organization_id}/{check_id}.png`.

- [ ] **Step 1: Write failing tests**: owner gets the PNG, other organization 404, pruning deletes the file, over-200 KB image is dropped not stored.
- [ ] **Step 2: Run** `php artisan test --filter=GetCheckScreenshotTest` Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: keep screenshots of failed browser checks`

### Task 5: Deployment

**Files:**
- Modify: `kule/compose.yaml`, `kule/deploy/` (follow what the Hetzner plan established), `web.env.vps` documentation of `BROWSER_RUNNER_URL`, `BROWSER_RUNNER_TOKEN`, queue worker for `checks-browser`
- Test: a smoke script `kule/deploy/smoke-browser-runner.sh` that posts one `goto` step to a public page and one to `http://169.254.169.254/` and asserts the second is blocked

**Interfaces:**
- Produces: runner on an internal Docker network `kule-internal` with egress rules denying RFC 1918, link-local and metadata ranges at the host firewall (`DOCKER-USER` chain).

- [ ] **Step 1: Write the smoke script** with the two assertions.
- [ ] **Step 2: Run it against the local compose stack.** Expected: FAIL until the service exists.
- [ ] **Step 3: Add the service, queue worker and firewall rule documentation.**
- [ ] **Step 4: Run the smoke script.** Expected: PASS (public ok, metadata blocked).
- [ ] **Step 5: Commit** `feat: deploy the browser runner`

### Task 6: Frontend step builder

**Files:**
- Modify: monitor form and check detail under `kule-fe/src/app/(app)/monitors/`, `kule-fe/messages/*.json`, `docs/UPTIME.md`, `CHANGELOG.md`
- Test: vitest for the builder and screenshot display

**Interfaces:**
- Consumes: monitor `browser_steps`, `has_screenshot`, `browser_available`, screenshot endpoint of Task 4.

- [ ] **Step 1: Write failing tests**: type hidden when `browser_available` is false; secret fill fields render as password inputs and are write-only; failed check shows the screenshot and the failing step highlighted.
- [ ] **Step 2: Run** `npm run test`. Expected: FAIL.
- [ ] **Step 3: Implement** (step list like the API-flow builder; share the component if that plan landed first).
- [ ] **Step 4: Run** tests and typecheck. Expected: PASS.
- [ ] **Step 5: Commit** `feat: add browser check builder to the app`

## Self-review notes

Names consistent: `BrowserRunnerClient::run`, `BrowserRunResult`, `netGuard.isBlockedAddress`. The SSRF requirement is pinned in Tasks 1 and 5; the runner-down case in Tasks 2 and 3.
