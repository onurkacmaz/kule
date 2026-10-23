# Kule

A multi-tenant uptime monitoring and status page product built on top of
[laravel-saas-boilerplate](https://github.com/onurkacmaz/laravel-saas-boilerplate).
It adds two modules and leaves the boilerplate's own code untouched:

| Module | What it does |
|--------|--------------|
| `src/Features/Monitoring` | HTTP and heartbeat monitors, scheduled checks, incidents, alerts, uptime statistics |
| `src/Features/StatusPage` | Public status pages built from the organization's monitors |

Both follow the boilerplate's vertical slice layout
(`<Module>/<Feature>/{Application,Providers,Routes,Tests}`), with shared code in
`<Module>/Shared` and persistence in `<Module>/Infrastructure`.

## How the product uses the boilerplate

| Boilerplate feature | Used for |
|---------------------|----------|
| Registration, login, 2FA | Accounts; every sign-up gets a personal organization on the free plan |
| Organizations, invitations | Teams share monitors; on-call colleagues join through invitations |
| Custom roles and permissions | `monitors.manage`, `incidents.manage` and `status-pages.manage` permissions, attachable to custom roles (e.g. "On-call") and required with `tenant.permission` |
| Plans (`limits`, `features`) | Monitor and status page quotas, minimum check interval, check retention, Pro-only heartbeat monitors and branding |
| `subscription.required`, `rate.limit` | Creating monitors and status pages needs a subscription; every authenticated endpoint is rate limited per plan |
| Usage tracking | Outgoing check requests are metered as `checks`; monitors and status pages are counted in `GET /api/v1/usage` |
| Outgoing webhooks | `monitor.down`, `monitor.up` and `incident.acknowledged` events, signed and retried by the boilerplate, listed by `GET /api/v1/webhooks/events` |
| SSRF guard | Monitor URLs are validated when saved (`SafeUrl`) and re-checked before every request (`UrlGuard`) |
| Audit trail | Every write request is audited automatically; state changes are audited by the module |
| Organization settings | Timezone and formats in e-mails and daily uptime; `notification_preferences.email`; `advanced_analytics` (percentiles) and `custom_branding` flags |
| GDPR | Monitors created, incidents acknowledged and incident updates posted by a user are part of their export; erased organizations stop being monitored |
| Cache service | Public status pages are cached and forgotten when the page, its monitors or their incidents' titles and updates change |
| `security.check`, `throttle` | Public status pages |
| Scramble | The new endpoints appear in `/docs/api` with the tenant header |
| Localization | Answers in English or Turkish (`Accept-Language`); the modules' texts are in `src/Features/*/lang/tr.json`, and alerts follow each recipient's language |

## Plans

The module adds these limits and features to the boilerplate's plans
(`PlanSeeder::extend()`), and `MonitoringSeeder`, which `db:seed` runs after the
core seeders, creates the permissions:

| | Free | Pro |
|---|---|---|
| Monitors | 3 | 50 |
| Status pages | 1 | 10 |
| Shortest interval | 300 s | 30 s |
| Check history | 7 days | 90 days |
| Heartbeat monitors | – | ✓ |
| Status page branding | – | ✓ |

Plans without one of these limits, and organizations without a subscription,
fall back to `monitoring.defaults` (`src/Features/Monitoring/Config/monitoring.php`,
registered with `ResourceLimits::registerDefault()`). A limit of `-1` means
unlimited. Monitors and status pages also appear in the boilerplate's
`GET /api/v1/usage`.

### Plan changes

When an organization's plan changes (`OrganizationSubscriptionChanged`), its
monitors and status pages are brought in line with the new plan. Nothing is
deleted:
- Monitors above the limit are paused, newest first, and so are heartbeat monitors on plans without them. Each is audited as `monitor.paused_by_plan`.
- Intervals below the plan's minimum are raised to it.
- Public status pages above the limit are unpublished, newest first.

Resuming such a monitor or publishing such a page answers `402` until the plan
allows it; an upgrade does not resume anything by itself.

## API

All endpoints except the public ones need `Authorization: Bearer <token>` and
`X-Organization-Id`. Reads are open to every member; writes need the permission
shown (owners and admins hold every permission).

| Method | Endpoint | Permission |
|--------|----------|------------|
| `GET` | `/api/v1/monitors` (`search`, `status`, `type`, `paused`; `include=uptime` adds 30 days of daily availability per monitor) | – |
| `POST` | `/api/v1/monitors` | `monitors.manage`, `limit:monitors` |
| `GET` | `/api/v1/monitors/{id}` (availability over 24 h / 7 d / 30 d) | – |
| `PUT` | `/api/v1/monitors/{id}` | `monitors.manage` |
| `DELETE` | `/api/v1/monitors/{id}` | `monitors.manage` |
| `POST` | `/api/v1/monitors/{id}/pause`, `/resume` (`402` when the plan does not cover the monitor) | `monitors.manage` |
| `GET` | `/api/v1/monitors/{id}/checks` (`status`) | – |
| `GET` | `/api/v1/monitors/{id}/uptime?days=30` (days in the organization timezone) | – |
| `GET` | `/api/v1/incidents` (`status`, `monitor_id`), `/api/v1/incidents/{id}` | – |
| `POST` | `/api/v1/incidents/{id}/acknowledge` | `incidents.manage` |
| `PUT` | `/api/v1/incidents/{id}` (`title`, `null` for the monitor's name) | `incidents.manage` |
| `POST` | `/api/v1/incidents/{id}/updates` (`status`, `message`) | `incidents.manage` |
| `PUT`, `DELETE` | `/api/v1/incidents/{id}/updates/{update}` | `incidents.manage` |
| `GET` | `/api/v1/monitoring/usage` | – |
| `GET` | `/api/v1/status-pages`, `/api/v1/status-pages/{id}` | – |
| `POST` | `/api/v1/status-pages` | `status-pages.manage`, `limit:status_pages` |
| `PUT`, `DELETE` | `/api/v1/status-pages/{id}` | `status-pages.manage` |
| `GET` | `/api/v1/public/status-pages/{slug}` | public |
| `GET`, `POST`, `HEAD` | `/api/v1/heartbeats/{token}` | public |

### Monitors

```bash
curl -X POST http://localhost/api/v1/monitors \
  -H "Authorization: Bearer <token>" -H "X-Organization-Id: <organization>" \
  -d name=Shop -d url=https://shop.example.com/health -d keyword="All systems go" -d interval_seconds=300
```

- **HTTP** monitors request `url` with `method` (`GET`, `HEAD`, `POST`). A check
  passes when the status equals `expected_status` (or is below 400 when unset)
  and the body contains `keyword` (when set). Redirects are not followed.
- **Heartbeat** monitors (`type=heartbeat`, Pro) wait for a request on their
  `heartbeat.url` every `interval_seconds`, plus `heartbeat_grace_seconds`.
  `allowed_ips` restricts the senders (addresses or CIDR ranges).
- A monitor goes **down** after `failure_threshold` consecutive failed checks,
  which opens an incident. One successful check brings it **up** again and
  resolves the incident.

### Incidents

An incident can be given a `title`, shown instead of the monitor's name. The
team keeps visitors informed by posting **updates** on it: a `status`
(`investigating`, `identified`, `monitoring` or `resolved`) and a `message` of
up to 5,000 characters. Updates can be posted on open and resolved incidents,
edited and deleted; `GET /api/v1/incidents/{id}` lists them newest first. The
status of an update is what the team says: the incident itself is still
resolved by the monitor coming back up.

### Status pages

A status page shows the chosen monitors in order, with their status, 30-day
uptime and daily history, and the open and recently resolved incidents with
their title and updates. Visitors never see URLs, error messages or
identifiers of the checks.
Branding (`logo_url`, `accent_color`) needs a Pro plan, and is shown once the
organization turned the `custom_branding` flag on.

## Background processing

The module schedules its own commands; run the boilerplate's scheduler and
queue worker as usual.

| Command | Schedule | Purpose |
|---------|----------|---------|
| `monitors:dispatch` | every minute | Queues a `CheckMonitorJob` for every due monitor and meters the requests |
| `monitors:prune-checks` | daily | Deletes check results older than the plan's retention |

## Configuration

| Variable | Default | Description |
|----------|---------|-------------|
| `MONITORING_USER_AGENT` | `Kule/1.0 (+https://kule.watch)` | User agent of check requests |
| `MONITORING_DISPATCH_BATCH_SIZE` | `500` | Monitors queued per scheduler run |
| `MONITORING_STATUS_PAGE_CACHE_SECONDS` | `30` | Cache lifetime of public status pages; status changes show at once, uptime figures can be this old |

## Deployment

The product runs on Laravel Cloud. The `deploy` job of the CI workflow calls
the environment's deploy hook after every push to `main`, once tests, code
style and the security audit passed; a red check deploys nothing.

1. In Laravel Cloud, copy the environment's deploy hook URL and turn off
   push-to-deploy, so a push is not deployed twice (and not before CI).
2. Add the URL as the `LARAVEL_CLOUD_DEPLOY_HOOK` repository secret. Without
   it the job fails, so a missed deployment shows.
3. Deploy commands: `php artisan migrate --force && php artisan db:seed --force`
   (the seeders only create or update roles, permissions and plans).
4. Turn on the scheduler and run a queue worker: checks, alerts and webhooks
   go through the queue.

## Keeping up with the boilerplate

The repository keeps the boilerplate's history; pull its improvements with:

```bash
git remote add upstream https://github.com/onurkacmaz/laravel-saas-boilerplate.git
git fetch upstream
git merge upstream/main
```

The only boilerplate files this product changes are `bootstrap/providers.php`
(one line per module) and the CI workflow (its `deploy` job), so merges stay
simple. See [BOILERPLATE_GAPS.md](BOILERPLATE_GAPS.md) for what building this
product taught about the boilerplate.
