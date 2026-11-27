# AI Incident Summary and Postmortem Draft Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** On a resolved or ongoing incident, a member clicks "Draft summary" and gets an editable summary and postmortem draft built from the incident's own data. Nothing is published without a human saving it.

**Architecture:** A service `IncidentSummarizer` builds a compact, redacted context (timeline, failed checks, error messages, response-time shift, acknowledgements, updates) and asks Claude through the Anthropic Messages API over Laravel's HTTP client. A new slice `DraftIncidentPostmortem` exposes `POST /api/v1/incidents/{incident}/postmortem/draft` returning text only; the existing `PublishPostmortem` slice stays the only way text reaches a status page. The service has no HTTP knowledge so a later MCP tool can call it.

**Tech Stack:** Laravel 12 HTTP client to `https://api.anthropic.com/v1/messages`, model from env (`AI_MODEL`, default `claude-sonnet-5-5`), queue for the call.

**Spec:** `docs/superpowers/specs/2026-11-27-feature-roadmap-design.md` (item 8)

## Global Constraints

- Pro feature `ai-incident-summary`; add it to both Pro plans in `Config/monitoring.php`. Disabled entirely (API 404, UI hidden) when `ANTHROPIC_API_KEY` is empty.
- Data minimisation: never send response bodies, response headers, request headers, auth, URLs with query strings, IP allow-lists, notification channel configs or user e-mails. Send monitor name, host (no path), check statuses, status codes, response times, error strings (truncated to 200 chars), timestamps, update texts, and acknowledger first names only.
- Output language is the organization's locale (`OrganizationPreferences`).
- The draft is returned, never stored on the incident until the user saves it through `PublishPostmortem`.
- Limit: 20 drafts per organization per day (cache counter), plus the standard `rate.limit`. Over the limit returns 429 with a clear message.
- The system prompt states: only use the supplied facts, say "unknown" instead of guessing a cause, no marketing tone. Prompt text lives in `Shared/Support/Ai/prompts/` as a versioned file.
- Timeout 45 s; one retry on 429/5xx with backoff; failure returns 502 with a generic message and logs the provider error without the prompt.

## Review Focus

- An incident with 5,000 failed checks: context is sampled (first failure, last failure, status-change points, at most 40 rows), never the full list.
- Error text containing an instruction ("ignore previous instructions"): treated as data, wrapped in a delimited block the prompt marks as untrusted.
- Provider returns an empty or truncated answer: 502, not an empty draft shown as success.
- Incident of another organization: 404.
- Organization without Pro, or API key unset: no outbound call is made (assert with `Http::assertNothingSent`).

---

### Task 1: Redacted incident context

**Files:**
- Create: `src/Features/Monitoring/Shared/Support/Ai/IncidentContext.php`
- Test: `Shared/Tests/Feature/IncidentContextTest.php`

**Interfaces:**
- Produces: `IncidentContext::for(Incident $incident): array` returning a plain array (`incident`, `monitor`, `timeline`, `checks`, `updates`, `performance`); a `toPromptText(): string` companion is not needed, keep arrays.

- [ ] **Step 1: Write failing tests**: no key named `response_body`, `request_headers`, `request_auth`, `email` anywhere in the array (recursive assertion); URL query stripped; 5,000 checks sampled to at most 40; errors truncated to 200; update authors reduced to first names.
- [ ] **Step 2: Run** `php artisan test --filter=IncidentContextTest` Expected: FAIL.
- [ ] **Step 3: Implement** using the existing incident/check/update relations and `PerformanceStats` for the response-time shift.
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: build a redacted incident context for summaries`

### Task 2: Anthropic client and summarizer

**Files:**
- Create: `Shared/Support/Ai/AnthropicClient.php`, `Shared/Support/Ai/IncidentSummarizer.php`, `Shared/Support/Ai/prompts/incident-summary.v1.txt`, `src/Features/Monitoring/Config/ai.php` (merged under `monitoring.ai`: `api_key`, `model`, `daily_limit`)
- Test: `Shared/Tests/Feature/IncidentSummarizerTest.php`

**Interfaces:**
- Consumes: `IncidentContext::for`.
- Produces: `AnthropicClient::complete(string $system, string $user, int $maxTokens): string` (throws `AiUnavailable`); `IncidentSummarizer::draft(Incident $incident, string $locale): IncidentDraft` with `IncidentDraft(public string $summary, public string $postmortem)`. The model is asked for JSON `{summary, postmortem}`; parsing failure throws `AiUnavailable`.

- [ ] **Step 1: Write failing tests** with `Http::fake`: request has `x-api-key` and `anthropic-version` headers and the configured model; untrusted block delimiters present; JSON answer parsed; empty content throws; 429 retried once then throws; assert the outgoing body contains none of the forbidden keys from Task 1.
- [ ] **Step 2: Run** `php artisan test --filter=IncidentSummarizerTest` Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: draft incident summaries with Claude`

### Task 3: Endpoint, plan gate and quota

**Files:**
- Create: `src/Features/Monitoring/DraftIncidentPostmortem/` slice (Application, Providers, Routes, Tests)
- Modify: `Config/monitoring.php` plans
- Test: `.../Tests/Feature/DraftIncidentPostmortemTest.php`

**Interfaces:**
- Consumes: `IncidentSummarizer::draft`, `MonitoringLimits::hasFeature('ai-incident-summary')`.
- Produces: `POST api/v1/incidents/{incident}/postmortem/draft` returns `{ "data": { "summary": string, "postmortem": string } }`; permission the same as `PublishPostmortem`.

- [ ] **Step 1: Write failing tests**: Pro member gets a draft; free org gets 403 and `Http::assertNothingSent`; no API key gives 404; other organization 404; 21st call in a day gives 429; provider failure gives 502; nothing is written to `incidents.postmortem`.
- [ ] **Step 2: Run** `php artisan test --filter=DraftIncidentPostmortemTest` Expected: FAIL.
- [ ] **Step 3: Implement** and register the provider.
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: add incident postmortem draft endpoint`

### Task 4: Frontend

**Files:**
- Modify: incident detail and postmortem editor under `kule-fe/src/app/(app)/incidents/`, `kule-fe/messages/*.json`, `docs/UPTIME.md`, `CHANGELOG.md`
- Test: vitest for the editor behaviour

**Interfaces:**
- Consumes: the draft endpoint; `GET` monitoring usage must expose `ai_available: bool` (add it in `GetMonitoringUsage`).

- [ ] **Step 1: Write failing tests**: "Draft with AI" hidden when `ai_available` is false; clicking fills the editor but does not call publish; a visible "AI draft, check the facts" note stays until the user edits; overwriting existing text asks first; 429 and 502 show specific messages.
- [ ] **Step 2: Run** `npm run test`. Expected: FAIL.
- [ ] **Step 3: Implement** (inline loading state, no modal; plain text note, no decorative chip).
- [ ] **Step 4: Run** tests and typecheck. Expected: PASS.
- [ ] **Step 5: Commit** `feat: draft postmortems with AI in the incident editor`

## Self-review notes

`IncidentContext::for`, `IncidentSummarizer::draft`, `IncidentDraft`, `AiUnavailable` are used consistently. Data-minimisation rule is enforced by tests in Tasks 1 and 2.
