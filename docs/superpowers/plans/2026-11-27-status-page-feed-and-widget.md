# Status Page RSS/Atom Feed and Embeddable Widget Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every public status page offers an Atom feed of incidents, updates and maintenance, and a one-line `<script>` widget that shows the current status on a customer's own site.

**Architecture:** Two new slices under `StatusPage`: `GetStatusPageFeed` (Atom 1.0, built from the same data as `GetStatusPageHistory`) and `GetStatusPageWidget` (JSON for a tiny vanilla-JS script served from the Next.js frontend `public/`). Both honour password protection and the existing `status_page_cache_seconds`.

**Tech Stack:** Laravel 12, Atom 1.0 (RFC 4287), vanilla JS, Next.js route handler.

**Spec:** `docs/superpowers/specs/2026-11-27-feature-roadmap-design.md` (item 7)

## Global Constraints

- Atom only (one format; RSS readers all read it). Route: `GET api/v1/public/status-pages/{slug}/feed.atom`.
- Public routes use `throttle:status-page` + `security.check`, same as `GetPublicStatusPage`.
- Password-protected pages (Pro `status-page-private`): the feed and widget return 404 for locked pages, never the content.
- The widget must never block or break the host page: async script, no cookies, no global CSS, errors swallowed.
- Widget shows only: overall state, page name, link to the page. No incident text (customer's site may be public).

## Review Focus

- A page with zero incidents: valid feed with only the `<feed>` header and a stable `<updated>`.
- Incident titles with `&`, `<` and emoji: XML-escaped, valid UTF-8.
- Entry `<id>` must stay stable when an incident is edited (use `tag:` URI from incident id), `<updated>` must change.
- Custom-domain pages: links inside the feed use the custom domain, not kule.watch.
- Page language (`language` per page): entry titles are localized with it.

---

### Task 1: Atom writer

**Files:**
- Create: `src/Features/StatusPage/Shared/Support/AtomFeedWriter.php`
- Test: `src/Features/StatusPage/Shared/Tests/Feature/AtomFeedWriterTest.php` (follow where sibling StatusPage tests live)

**Interfaces:**
- Produces: `AtomFeedWriter::render(string $title, string $selfUrl, string $siteUrl, iterable $entries): string`; entry shape `['id' => string, 'title' => string, 'url' => string, 'updated' => CarbonImmutable, 'published' => ?CarbonImmutable, 'summary' => string]`. Uses `XMLWriter` (not string concatenation).

- [ ] **Step 1: Write failing tests** for escaping, empty entries, stable ids, ISO-8601 UTC dates.
- [ ] **Step 2: Run** the class. Expected: FAIL.
- [ ] **Step 3: Implement** with `XMLWriter`.
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: add Atom feed writer`

### Task 2: Feed endpoint

**Files:**
- Create: `src/Features/StatusPage/GetStatusPageFeed/` (Application, Providers, Routes, Tests)
- Test: `.../Tests/Feature/GetStatusPageFeedTest.php`

**Interfaces:**
- Consumes: `AtomFeedWriter::render`; the history query used by `GetStatusPageHistory` (extract it into a shared class under `StatusPage/Shared/Support/` if it is inline, keeping that slice's tests green).
- Produces: route `api.v1.public.status-pages.feed`; last 50 entries across incidents, incident updates, maintenance windows, newest first; `Content-Type: application/atom+xml; charset=utf-8`.

- [ ] **Step 1: Write failing tests** `test_feed_lists_incidents_and_maintenance`, `test_unlisted_monitors_are_not_leaked` (monitors not on the page never appear), `test_locked_page_returns_404`, `test_unknown_slug_404`, `test_postmortem_is_included_only_when_published`, `test_localized_titles`.
- [ ] **Step 2: Run** `php artisan test --filter=GetStatusPageFeedTest` Expected: FAIL.
- [ ] **Step 3: Implement** handler + controller; cache with `status_page_cache_seconds`; register provider.
- [ ] **Step 4: Run.** Expected: PASS, and the `GetStatusPageHistory` tests still PASS.
- [ ] **Step 5: Commit** `feat: serve status page incidents as an Atom feed`

### Task 3: Widget data endpoint

**Files:**
- Create: `src/Features/StatusPage/GetStatusPageWidget/` slice
- Test: `.../Tests/Feature/GetStatusPageWidgetTest.php`

**Interfaces:**
- Produces: `GET api/v1/public/status-pages/{slug}/widget` returning `{ "status": "operational|degraded_performance|partial_outage|major_outage|maintenance", "name": string, "url": string, "updated_at": ISO8601 }` with `Access-Control-Allow-Origin: *` and `Cache-Control: public, max-age=60`. Reuse the status page's existing overall-status computation (do not re-derive it).

- [ ] **Step 1: Write failing tests** for each status value, CORS header, locked page 404, no incident text in body.
- [ ] **Step 2: Run** filter. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: add status page widget endpoint`

### Task 4: Widget script and settings UI

**Files:**
- Create: `kule-fe/public/widget.js`
- Modify: status page settings screen under `kule-fe/src/app/(app)/status-pages/`, `kule-fe/messages/*.json`
- Test: vitest test for the snippet generator; a jsdom test for `widget.js`

**Interfaces:**
- Consumes: the widget endpoint of Task 3.
- Produces: embed snippet `<script async src="https://kule.watch/widget.js" data-page="{slug}"></script>`; the script renders one inline link ("All systems operational" / "Partial outage") into a `<span>` inserted at the script tag, text colour inherited from the host.

- [ ] **Step 1: Write failing tests**: script inserts text for `operational`, shows nothing on fetch failure, never throws.
- [ ] **Step 2: Run** `npm run test`. Expected: FAIL.
- [ ] **Step 3: Implement** `widget.js` (no dependencies, under 2 KB) and a settings panel with the copyable snippet and the feed URL.
- [ ] **Step 4: Run tests and `npm run typecheck`.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: add embeddable status widget and feed links`

## Self-review notes

Names used consistently: `AtomFeedWriter::render`, route names, `widget` endpoint. Feed and widget share the locked-page rule.
