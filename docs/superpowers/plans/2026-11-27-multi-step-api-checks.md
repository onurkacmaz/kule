# Multi-step API Checks Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** One HTTP monitor can run an ordered list of requests, passing values from earlier responses (a token, an id) into later ones, and fail with the step that broke.

**Architecture:** A new monitor type `api_flow` holding `steps` (JSON, max 10). `ApiFlowRunner` executes the steps in order by reusing the single-request logic of `MonitorProbe` (extract `send`, redirect loop and SSRF check into a reusable `HttpStepClient`), keeps a variable bag, and returns one `CheckResult` whose response time is the total and whose `error` names the failing step. Existing `ResponseAssertions` are reused per step.

**Tech Stack:** Laravel 12 HTTP client, existing `ResponseAssertions`.

**Spec:** `docs/superpowers/specs/2026-11-27-feature-roadmap-design.md` (item 1)

## Global Constraints

- Pro feature `multi-step-checks`, checked with `MonitoringLimits::hasFeature`; add it to `pro-monthly` and `pro-yearly` in `Config/monitoring.php`. A downgrade pauses such monitors through `PlanReconciler` like other Pro features.
- Max 10 steps, max 30 s total (`timeout_seconds` is the total budget, per-step timeout is the remaining budget).
- Every URL, including ones built from variables and every redirect hop, passes `UrlGuard::isAllowed` before the request. Variables may only appear in path, query, headers and body, never in the scheme or host (host is fixed per step at save time).
- Variable syntax `{{name}}`; extraction rules: `{ "name": string, "from": "json"|"header"|"body_regex", "path": string }` (`json` uses dot paths, same as `ResponseAssertions`).
- Secrets: step headers and bodies are stored like `request_auth` (encrypted column). Failed-step response headers/body keep the existing 4096-byte truncation and must have extracted secrets redacted (replace any extracted variable value with `***`).
- Extracted values are never logged and never returned by the API.

## Review Focus

- Step 2 references a variable step 1 failed to extract: DOWN at step 1 with "variable `token` not found", not a literal `{{token}}` sent over the wire.
- Variable value containing CRLF: rejected (header injection).
- Redirect to a private address in step 3: DOWN, steps 4+ not run.
- Total budget exhausted mid-flow: DOWN with "timed out at step N", not a PHP timeout.
- Degraded threshold applies to the total time; per-step times are stored for the detail view.

---

### Task 1: Extract a reusable HTTP step client

**Files:**
- Create: `src/Features/Monitoring/Shared/Support/HttpStepClient.php`
- Modify: `src/Features/Monitoring/Shared/Support/MonitorProbe.php` (delegate `request`, `send`)
- Test: existing `Shared/Tests/Feature/MonitorProbeTest.php` must stay green; add `HttpStepClientTest.php`

**Interfaces:**
- Produces: `HttpStepClient::send(array $spec, int $timeoutSeconds): Illuminate\Http\Client\Response|CheckResult` where `$spec` has `method, url, headers, body, auth, follow_redirects`; returns a `CheckResult::down(...)` for SSRF/connection failures, otherwise the `Response`. `MonitorProbe` behaviour is unchanged.

- [ ] **Step 1: Write failing tests** for `HttpStepClientTest`: private address refused, redirect hop to private refused, 303 turns POST into GET.
- [ ] **Step 2: Run** `php artisan test --filter=HttpStepClientTest` Expected: FAIL.
- [ ] **Step 3: Implement** by moving code out of `MonitorProbe`, no behaviour change.
- [ ] **Step 4: Run** `php artisan test --filter=MonitorProbeTest` and `--filter=HttpStepClientTest`. Expected: PASS.
- [ ] **Step 5: Commit** `refactor: extract HttpStepClient from MonitorProbe`

### Task 2: Variables and the flow runner

**Files:**
- Create: `Shared/Support/ApiFlow/VariableBag.php`, `Shared/Support/ApiFlow/ApiFlowRunner.php`
- Test: `Shared/Tests/Feature/ApiFlowRunnerTest.php`

**Interfaces:**
- Consumes: `HttpStepClient::send`, `ResponseAssertions::firstFailure(array $assertions, Response $response, int $responseTime): ?string`.
- Produces: `VariableBag::interpolate(string $template): string` (throws `MissingVariable`), `VariableBag::extract(Response $response, array $rule): void`; `ApiFlowRunner::run(Monitor $monitor): CheckResult` with `statusCode` of the last step and `responseHeaders/Body` of the failing step (redacted).

- [ ] **Step 1: Write failing tests** with `Http::fake`: login then profile call passes; missing variable fails at the right step; CRLF variable rejected; budget exhausted; redaction of the token in the stored failing body; per-step assertion failure names the step (`Step 2 "Get profile": Unexpected HTTP status 401.`).
- [ ] **Step 2: Run** `php artisan test --filter=ApiFlowRunnerTest` Expected: FAIL.
- [ ] **Step 3: Implement** runner and bag.
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: run multi-step API flows`

### Task 3: Monitor type, validation, plan gate

**Files:**
- Modify: `Shared/Enums/MonitorType.php` (`API_FLOW = 'api_flow'`), `Shared/Support/MonitorRules.php`, `Shared/Support/MonitorProbe.php` (arm calling `ApiFlowRunner`), `Infrastructure/Eloquent/Models/Monitor.php`, `Config/monitoring.php`, `Shared/Support/PlanReconciler.php`
- Create: migration `2026_11_27_000005_add_steps_to_monitors_table.php` (`steps` text, encrypted JSON cast)
- Test: `CreateMonitor/Tests/Feature/CreateApiFlowMonitorTest.php`, `Shared/Tests/Feature/PlanDowngradeTest.php` addition

**Interfaces:**
- Produces: validation for `steps.*.{name,method,url,headers,body,extract,assertions,expected_status}`; free plan creating `api_flow` gets 403 with the standard feature-gate message; downgrade pauses `api_flow` monitors.

- [ ] **Step 1: Write failing tests**: Pro can create, free gets 403, 11 steps rejected, variable in host rejected, downgrade pauses.
- [ ] **Step 2: Run** the two test classes. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: add api_flow monitor type for Pro`

### Task 4: Per-step results and frontend builder

**Files:**
- Modify: check storage (`monitor_checks` gains nullable `steps` JSON: `[{name, status_code, response_time_ms, ok}]`; new migration), `MonitorCheckResource.php`, frontend monitor form and check detail under `kule-fe/src/app/(app)/monitors/`, `kule-fe/messages/*.json`, `CHANGELOG.md`, `docs/UPTIME.md`
- Test: backend resource test; vitest for the step builder

**Interfaces:**
- Consumes: runner output; `CheckResult` gains an optional `?array $steps = null` (update `withResponse` and `fromRegion` to carry it).

- [ ] **Step 1: Write failing tests**: check detail returns per-step timings; builder adds, reorders and removes steps; extract rule UI produces the `extract` shape of Global Constraints.
- [ ] **Step 2: Run** backend filter and `npm run test`. Expected: FAIL.
- [ ] **Step 3: Implement** a vertical step list with an "Add step" action and a variable hint (`{{token}}`) next to inputs.
- [ ] **Step 4: Run** both suites and typecheck. Expected: PASS.
- [ ] **Step 5: Commit** `feat: show and edit API flow steps in the app`

## Self-review notes

`HttpStepClient`, `VariableBag`, `ApiFlowRunner` names match across tasks. Pro gating and the SSRF rule are each pinned by a test.
