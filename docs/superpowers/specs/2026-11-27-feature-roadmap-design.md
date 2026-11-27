# Kule feature roadmap (Nov 2026): design

Status: requested by the owner on 2026-11-27. Kule has run in production for days without errors. Each item below has its own plan in `docs/superpowers/plans/`. No code is written yet.

## Intent

Keep Kule's free tier useful, give Pro more reasons to exist, and close the gaps where competing uptime tools charge for a feature Kule lacks. Items are independent: each plan ships working software on its own and can be built in any order.

## In scope (8 plans)

| # | Plan | Plan feature flag |
|---|------|-------------------|
| 1 | Multi-step API checks | `multi-step-checks` (Pro) |
| 2 | Browser (Playwright) checks | `browser-checks` (Pro) |
| 3 | SMTP, UDP and gRPC checks | none (all plans) |
| 4 | Web push / PWA alerts | none (all plans) |
| 5 | Inbound integrations (Sentry, Grafana, Datadog) | none (all plans) |
| 6 | On-call iCal feed | none (all plans) |
| 7 | Status page RSS/Atom feed and embeddable widget | none (all plans) |
| 8 | AI incident summary and postmortem draft | `ai-incident-summary` (Pro) |

## Non-goals

- Terraform provider (owner declined).
- MCP server for Kule: wanted, but later. Plan 8's summary service is built so an MCP tool can call it.
- Real user monitoring, log ingestion, a native mobile app.

## Anti-goals

- No feature may weaken the SSRF guard (`UrlGuard`) or let a customer run arbitrary code on Kule's servers.
- Nothing may auto-publish AI text to a public status page.
- No new background service that cannot be turned off by env config (browser runner, AI).

## Suggested build order (cheapest value first)

6, 7, 3, 4, 5, 1, 8, 2. Plan 2 is last because it needs a new deployable runner.

## Approaches considered (cross-cutting)

- **New monitor types vs. a generic "check plugin" interface.** Plans 1, 3 and 5 add enum cases to `MonitorType` and branch in `MonitorProbe::probe`, exactly like TCP/DNS/ping. A plugin interface would be cleaner on paper but adds a layer for five types. Chosen: extend the enum (matches the codebase).
- **Inbound integrations as a channel vs. as a monitor type.** An incident needs a monitor (`incidents.monitor_id`). Chosen: an `inbound` monitor type with a token URL, like heartbeat, so incidents, alerts, status pages and SLA all work unchanged.
- **Browser checks: raw scripts vs. declarative steps.** Chosen: declarative steps (goto, click, fill, expect) run by an isolated runner. Raw JS from customers would be remote code execution.
