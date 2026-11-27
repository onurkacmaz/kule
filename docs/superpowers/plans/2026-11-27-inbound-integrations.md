# Inbound Integrations (Sentry, Grafana, Datadog) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A customer pastes a Kule URL into Sentry, Grafana or Datadog as a webhook target, and alerts from those tools open and resolve Kule incidents, so on-call, escalation, status pages and SLA work for them too.

**Architecture:** A new monitor type `inbound` (token URL, like `heartbeat`). `ReceiveInboundAlert` finds the monitor by token, picks a provider adapter (`sentry`, `grafana`, `datadog`, plus `generic`), the adapter turns the payload into `InboundSignal(state: firing|resolved, title, detail)`, and the handler calls `MonitorStatusRecorder::record` with `CheckResult::down/up`. Nothing downstream changes.

**Tech Stack:** Laravel 12, PHPUnit; fixtures are real sample payloads saved under `Tests/Fixtures/`.

**Spec:** `docs/superpowers/specs/2026-11-27-feature-roadmap-design.md` (item 5)

## Global Constraints

- Available on all plans; counts toward the `monitors` limit.
- Route: `ANY api/v1/inbound/{token}`, throttled with a new `inbound` limiter (same shape as `heartbeat`), NOT behind `security.check` (see the comment in `ReceiveHeartbeat/Routes/api.php`).
- The token is the credential (64 random chars). Optional per-monitor `allowed_ips` is honoured via `IpWhitelist::allows`, like heartbeats.
- Signed providers: if the provider signs its webhooks, the monitor may store a shared secret (encrypted) and the adapter verifies it: Sentry `Sentry-Hook-Signature` (HMAC-SHA256), Datadog and Grafana through a custom header or basic auth the customer sets. A wrong signature returns 401.
- A paused monitor ignores the payload and returns 202.
- The adapter must never throw on unknown payloads: unknown shape returns 422 with a short reason.
- Sentry/Grafana/Datadog payload formats must be checked against each product's current docs while writing the fixtures (do not rely on memory).

## Review Focus

- Duplicate `firing` deliveries (providers retry): idempotent, no second incident, no second alert.
- `resolved` for an unknown or already-resolved alert: 200, no error, no phantom incident.
- Grafana unified alerting sends several alerts in one payload: one down if any is firing, up only when all are resolved.
- Very large payloads: reject over 256 KB with 413 before parsing.
- Title and detail contain HTML or markdown: stored as text, escaped on output (status pages and emails).

---

### Task 1: Monitor type and token

**Files:**
- Modify: `Shared/Enums/MonitorType.php` (`INBOUND = 'inbound'`), `Shared/Support/MonitorRules.php`, `Infrastructure/Eloquent/Models/Monitor.php`, `Shared/Support/MonitorProbe.php` (INBOUND is never actively probed; mirror how `HEARTBEAT` is handled in `DispatchDueChecks`)
- Create: migration `2026_11_27_000004_add_inbound_options_to_monitors_table.php`
- Test: `CreateMonitor/Tests/Feature/CreateInboundMonitorTest.php`

**Interfaces:**
- Produces: columns `inbound_token` (string 64, unique, nullable), `inbound_provider` (string, one of `sentry|grafana|datadog|generic`), `inbound_secret` (text encrypted, nullable); create rule: `inbound_provider` required for `type=inbound`; response includes the full URL and masks the secret.

- [ ] **Step 1: Write failing tests**: creating returns a URL with the token; unknown provider rejected; inbound monitors are skipped by the scheduler.
- [ ] **Step 2: Run** `php artisan test --filter=CreateInboundMonitorTest` Expected: FAIL.
- [ ] **Step 3: Implement** (copy the heartbeat token generation).
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: add inbound monitor type`

### Task 2: Adapters

**Files:**
- Create: `src/Features/Monitoring/Shared/Support/Inbound/InboundSignal.php`, `InboundAdapter.php` (interface), `SentryAdapter.php`, `GrafanaAdapter.php`, `DatadogAdapter.php`, `GenericAdapter.php`, `InboundAdapters.php` (provider name to adapter)
- Create: `.../Shared/Tests/Fixtures/inbound/*.json`
- Test: `Shared/Tests/Feature/InboundAdaptersTest.php`

**Interfaces:**
- Produces: `InboundSignal(public InboundState $state, public string $title, public ?string $detail)`; enum `InboundState { FIRING, RESOLVED }`; `InboundAdapter::parse(Request $request, ?string $secret): InboundSignal` throws `InvalidInboundPayload` (422) or `InvalidInboundSignature` (401); `InboundAdapters::for(string $provider): InboundAdapter`. `GenericAdapter` accepts `{ "status": "firing|resolved|down|up", "title": string, "detail"?: string }`.

- [ ] **Step 1: Write failing tests** per adapter using fixtures: firing, resolved, bad signature, malformed payload; Grafana multi-alert rule from Review Focus.
- [ ] **Step 2: Run** `php artisan test --filter=InboundAdaptersTest` Expected: FAIL.
- [ ] **Step 3: Implement** adapters (HMAC compared with `hash_equals`).
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: parse sentry, grafana and datadog alerts`

### Task 3: Receiver endpoint

**Files:**
- Create: `src/Features/Monitoring/ReceiveInboundAlert/` slice (Application, Providers, Routes, Tests)
- Modify: rate limiter registration where `heartbeat` is defined
- Test: `.../Tests/Feature/ReceiveInboundAlertTest.php`

**Interfaces:**
- Consumes: `InboundAdapters::for`, `MonitorStatusRecorder::record(Monitor, CheckResult)`, `CheckResult::down/up`, `IpWhitelist::allows`.
- Produces: `ANY api/v1/inbound/{token}` named `api.v1.inbound.receive`, returns 202 `{ "status": "recorded" }`.

- [ ] **Step 1: Write failing tests**: firing opens one incident with the title; resolved closes it; duplicate firing is idempotent; unknown token 404; paused 202 and nothing recorded; wrong IP 403; oversized body 413; bad signature 401; incident alert reaches a notification channel (use the `MonitoringFixtures` helpers).
- [ ] **Step 2: Run** `php artisan test --filter=ReceiveInboundAlertTest` Expected: FAIL.
- [ ] **Step 3: Implement** handler modelled on `ReceiveHeartbeatHandler`; store the signal title as `CheckResult` error text so it shows as the incident cause.
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: receive alerts from external monitoring tools`

### Task 4: Frontend and docs

**Files:**
- Modify: monitor form (new type "Incoming alerts" with provider select and secret field), monitor detail page (show URL with copy and per-provider setup steps), `kule-fe/messages/*.json`, `docs/UPTIME.md`, `CHANGELOG.md`
- Test: vitest for the form and the setup-steps component

**Interfaces:**
- Consumes: the monitor API fields of Task 1.

- [ ] **Step 1: Write failing tests**: provider change swaps the setup steps; the secret is write-only.
- [ ] **Step 2: Run** `npm run test`. Expected: FAIL.
- [ ] **Step 3: Implement** (short numbered steps per provider, plain text, no screenshots).
- [ ] **Step 4: Run** tests and typecheck. Expected: PASS.
- [ ] **Step 5: Commit** `feat: add incoming alerts monitors to the app`

## Self-review notes

Types consistent: `InboundSignal`, `InboundAdapter::parse`, `InboundAdapters::for`. Review Focus items are each pinned by a Task 2 or 3 test.
