# On-call iCal Feed Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let a member subscribe to an on-call schedule (all shifts, or only their own) from Google Calendar, Apple Calendar or Outlook through a secret URL.

**Architecture:** A new slice `Monitoring/GetOnCallScheduleIcal` serves `text/calendar` from a public, token-authenticated route. Shifts come from the existing `OnCallSchedule::timeline()` (overrides already merged). The token lives on the schedule (one for all shifts) and can be rotated. No new dependency: iCalendar is rendered by a small class.

**Tech Stack:** Laravel 12, PHPUnit feature tests, RFC 5545 text.

**Spec:** `docs/superpowers/specs/2026-11-27-feature-roadmap-design.md` (item 6)

## Global Constraints

- Code, comments and commit messages in English. Every user-facing string goes in the slice's `lang/` files for each locale the Monitoring slice already ships.
- Public route uses `throttle:status-page` style throttling and NOT `auth:sanctum` (calendar apps cannot send headers). The token is the only credential: 40+ random chars, compared with `hash_equals`.
- Invalid or rotated token returns 404, never 403 (do not reveal that a schedule exists).
- Response carries `Cache-Control: private, max-age=300`.

## Review Focus

- A schedule with no members: valid empty calendar, not a 500.
- A shift crossing a DST change: `DTSTART`/`DTEND` are UTC (`Z`), never floating local time.
- Summary text with commas, semicolons, newlines or non-ASCII: escaped per RFC 5545 and lines folded at 75 octets.
- An override that replaces a shift: the feed shows the covering person, once, not both.
- A deleted schedule or a deactivated organization: 404.

---

### Task 1: Token column and rotation

**Files:**
- Create: `src/Features/Monitoring/Infrastructure/Eloquent/Migrations/2026_11_27_000001_add_ical_token_to_on_call_schedules.php`
- Modify: `src/Features/Monitoring/Infrastructure/Eloquent/Models/OnCallSchedule.php`
- Create: `src/Features/Monitoring/RotateOnCallIcalToken/` slice (Application, Providers, Routes, Tests) mirroring `DeleteOnCallSchedule`
- Test: `src/Features/Monitoring/RotateOnCallIcalToken/Tests/Feature/RotateOnCallIcalTokenTest.php`

**Interfaces:**
- Produces: `on_call_schedules.ical_token` (string, 64, unique, nullable until first use); `OnCallSchedule::icalToken(): string` (creates and saves a token if null); `POST api/v1/on-call-schedules/{onCallSchedule}/ical-token` returns `{ "data": { "url": string } }` and replaces the token; permission `schedules.manage` or whatever `UpdateOnCallSchedule` already requires (copy it).

- [ ] **Step 1: Write failing tests** `test_member_with_permission_gets_url_containing_token`, `test_rotating_changes_the_token`, `test_other_organization_gets_404`.
- [ ] **Step 2: Run** `php artisan test --filter=RotateOnCallIcalTokenTest` Expected: FAIL (route missing).
- [ ] **Step 3: Implement** migration, `icalToken()` using `Str::random(64)`, controller/handler returning the full URL built with `route('api.v1.public.on-call-schedules.ical', $token)`.
- [ ] **Step 4: Run tests.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: add rotatable iCal token to on-call schedules`

### Task 2: iCalendar renderer

**Files:**
- Create: `src/Features/Monitoring/Shared/Support/IcalendarWriter.php`
- Test: `src/Features/Monitoring/Shared/Tests/Feature/IcalendarWriterTest.php` (or a Unit test if the project has a unit suite for Support classes)

**Interfaces:**
- Produces: `IcalendarWriter::render(string $calendarName, iterable $events): string` where each event is `['uid' => string, 'start' => CarbonImmutable, 'end' => CarbonImmutable, 'summary' => string, 'description' => ?string]`. Output uses CRLF, `PRODID:-//Kule//On-call//EN`, `X-WR-CALNAME`, UTC times (`20261127T090000Z`), `DTSTAMP`, stable `UID` of the form `{schedule-id}-{start-timestamp}@kule.watch`.

- [ ] **Step 1: Write failing tests** pinning: escaping of `, ; \ \n`, folding of a 200-char summary at 75 octets with a leading space on continuation lines, multi-byte characters never split mid-sequence, CRLF line endings, empty event list yields valid `BEGIN:VCALENDAR`/`END:VCALENDAR`.
- [ ] **Step 2: Run** the test class. Expected: FAIL.
- [ ] **Step 3: Implement** `IcalendarWriter` (fold by bytes, using `mb_strcut`).
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: add iCalendar writer`

### Task 3: Public feed route

**Files:**
- Create: `src/Features/Monitoring/GetOnCallScheduleIcal/` slice (Application: command, handler, controller; Providers; Routes/api.php; Tests)
- Test: `.../Tests/Feature/GetOnCallScheduleIcalTest.php`

**Interfaces:**
- Consumes: `OnCallSchedule::timeline(int $count, ?CarbonImmutable $at)` (from Task context: already merges overrides), `IcalendarWriter::render`, `OnCallSchedule::icalToken()`.
- Produces: `GET api/v1/public/on-call-schedules/{token}/calendar.ics` named `api.v1.public.on-call-schedules.ical`, optional `?user={userId}` limits to one person. Window: 14 days back to 90 days ahead. Summary format `On call: {name}`.

- [ ] **Step 1: Write failing tests** `test_returns_text_calendar_with_shifts`, `test_unknown_token_returns_404`, `test_rotated_token_stops_working`, `test_user_filter_keeps_only_that_persons_shifts`, `test_override_replaces_original_shift`, `test_schedule_without_members_returns_empty_calendar`, `test_deactivated_organization_returns_404`, `test_content_type_is_text_calendar`.
- [ ] **Step 2: Run** `php artisan test --filter=GetOnCallScheduleIcalTest` Expected: FAIL.
- [ ] **Step 3: Implement** the handler (lookup by token with `withoutOrganization()`, like `ReceiveHeartbeatHandler`) and controller with headers `Content-Type: text/calendar; charset=utf-8`, `Content-Disposition: inline; filename="on-call.ics"`. Register the provider next to the other slices.
- [ ] **Step 4: Run tests.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: serve on-call schedules as an iCal feed`

### Task 4: Frontend: subscribe button

**Files:**
- Modify: the on-call schedule page under `kule-fe/src/app/(app)/` (find with `grep -ril "on-call" kule-fe/src`), `kule-fe/messages/*.json`
- Test: a vitest component test beside the component, following sibling tests

**Interfaces:**
- Consumes: `POST /on-call-schedules/{id}/ical-token`.

- [ ] **Step 1: Write failing test** that clicking "Subscribe in calendar" calls the endpoint and shows the URL with a copy control.
- [ ] **Step 2: Run** `npm run test -- <file>` Expected: FAIL.
- [ ] **Step 3: Implement** a button, a `webcal://` link derived from the URL, and a "Reset link" action with a confirmation (resetting breaks existing subscriptions). Plain buttons, no pill-icon-tile decoration.
- [ ] **Step 4: Run test and `npm run typecheck`.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: add calendar subscription to the on-call page`

## Self-review notes

Spec coverage: token (T1), format (T2), feed (T3), UI (T4). Names match across tasks (`icalToken`, `IcalendarWriter::render`).
