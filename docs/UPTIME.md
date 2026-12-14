# Kule

A multi-tenant uptime monitoring and status page product built on top of
[laravel-saas-boilerplate](https://github.com/onurkacmaz/laravel-saas-boilerplate).
It adds two modules and leaves the boilerplate's own code untouched:

| Module | What it does |
|--------|--------------|
| `src/Features/Monitoring` | HTTP, API flow, heartbeat, incoming alert, TCP, DNS, ping, SMTP, UDP, gRPC and browser monitors, scheduled checks, incidents, alerts and notification channels, uptime statistics |
| `src/Features/StatusPage` | Public status pages built from the organization's monitors |

Both follow the boilerplate's vertical slice layout
(`<Module>/<Feature>/{Application,Providers,Routes,Tests}`), with shared code in
`<Module>/Shared` and persistence in `<Module>/Infrastructure`.

## How the product uses the boilerplate

| Boilerplate feature | Used for |
|---------------------|----------|
| Registration, login, 2FA | Accounts; every sign-up gets a personal organization on the free plan |
| Organizations, invitations | Teams share monitors; on-call colleagues join through invitations |
| Custom roles and permissions | `monitors.manage`, `incidents.manage`, `status-pages.manage` and `alerting.manage` permissions, attachable to custom roles (e.g. "On-call") and required with `tenant.permission` |
| Plans (`limits`, `features`) | Monitor, status page and notification channel quotas, minimum check interval, check retention, Pro-only heartbeat and multi-step API monitors, branding and incident-tool channels |
| `subscription.required`, `rate.limit` | Creating monitors and status pages needs a subscription; every authenticated endpoint is rate limited per plan |
| Usage tracking | Outgoing check requests are metered as `checks`; monitors, status pages and notification channels are counted in `GET /api/v1/usage` |
| Outgoing webhooks | `monitor.down`, `monitor.up` and `incident.acknowledged` events, signed and retried by the boilerplate, listed by `GET /api/v1/webhooks/events` |
| SSRF guard | Monitor URLs are validated when saved (`SafeUrl`) and re-checked before every request (`UrlGuard`) |
| Audit trail | Every write request is audited automatically; state changes are audited by the module |
| Organization settings | Timezone and formats in e-mails and daily uptime; `notification_preferences.email`; `advanced_analytics` (percentiles), `custom_branding` flags; the module keeps its own settings (`weekly_report`) in `monitoring_settings` |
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
| Multi-step API checks | – | ✓ |
| Browser monitors | – | 3 |
| Status page branding | – | ✓ |
| Custom status page domains | – | ✓ |
| Password-protected status pages and e-mail subscribers | – | ✓ |
| Notification channels | 3 | 25 |
| PagerDuty, Opsgenie and SMS channels | – | ✓ |

Plans without one of these limits, and organizations without a subscription,
fall back to `monitoring.defaults` (`src/Features/Monitoring/Config/monitoring.php`,
registered with `ResourceLimits::registerDefault()`). A limit of `-1` means
unlimited. Monitors and status pages also appear in the boilerplate's
`GET /api/v1/usage`.

### Plan changes

When an organization's plan changes (`OrganizationSubscriptionChanged`), its
monitors and status pages are brought in line with the new plan. Nothing is
deleted:
- Monitors above the limit are paused, newest first, and so are heartbeat and API flow monitors on plans without them. Each is audited as `monitor.paused_by_plan`.
- Intervals below the plan's minimum are raised to it.
- Public status pages above the limit are unpublished, newest first.
- Custom domains are suspended on plans without them and removed from the hosting provider; an upgrade brings them back, checking the ownership record again.
- PagerDuty, Opsgenie and SMS channels are turned off on plans without them (`disabled_reason: plan`) and turned back on by an upgrade; channels the team turned off stay off.

A failed renewal payment is not a plan change yet: the subscription is past due
and keeps its plan for the boilerplate's payment grace period
(`BILLING_PAST_DUE_GRACE_DAYS`, 7 days) while Stripe or Paddle retries it. Only
then do the free limits apply. Check history is not deleted below the paid
plan's retention while the subscription is past due, even after the grace
period: `monitors:prune-checks` waits until it has ended.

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
| `GET` | `/api/v1/monitors/{id}/performance?period=24h` (`24h`, `7d`, `30d`: p50, p95 and p99 response times per bucket and region) | – |
| `GET` | `/api/v1/incidents` (`status`, `monitor_id`), `/api/v1/incidents/{id}` | – |
| `POST` | `/api/v1/incidents/{id}/acknowledge` | `incidents.manage` |
| `GET`, `POST` | `/api/v1/public/incident-acknowledgements/{token}` (the link in outage alerts) | public |
| `PUT` | `/api/v1/incidents/{id}` (`title`, `null` for the monitor's name) | `incidents.manage` |
| `POST` | `/api/v1/incidents/{id}/updates` (`status`, `message`) | `incidents.manage` |
| `PUT`, `DELETE` | `/api/v1/incidents/{id}/updates/{update}` | `incidents.manage` |
| `GET` | `/api/v1/monitoring/usage` | – |
| `POST` | `/api/v1/monitors/bulk` (`action`: `pause`, `resume`, `delete`, `add_tags`, `remove_tags`) | `monitors.manage` |
| `POST` | `/api/v1/monitors/import` (`source`: `csv` with `content`, or `uptimerobot` with `api_key`) | `monitors.manage` |
| `GET` | `/api/v1/reports/sla` (`month=YYYY-MM`, `format=csv`) | – |
| `GET`, `PUT` | `/api/v1/monitoring/settings` (`weekly_report`) | –, admins |
| `GET` | `/api/v1/maintenance-windows` (`status`), `/api/v1/maintenance-windows/{id}` | – |
| `POST` | `/api/v1/maintenance-windows` | `monitors.manage` |
| `PUT`, `DELETE` | `/api/v1/maintenance-windows/{id}` | `monitors.manage` |
| `GET` | `/api/v1/on-call-schedules`, `/api/v1/on-call-schedules/{id}`, `/api/v1/escalation-policies`, `/api/v1/escalation-policies/{id}` | – |
| `POST` | `/api/v1/on-call-schedules`, `/api/v1/escalation-policies` | `alerting.manage` |
| `PUT`, `DELETE` | `/api/v1/on-call-schedules/{id}`, `/api/v1/escalation-policies/{id}` | `alerting.manage` |
| `POST` | `/api/v1/on-call-schedules/{id}/overrides` | `alerting.manage` |
| `DELETE` | `/api/v1/on-call-schedules/{id}/overrides/{override}` | `alerting.manage` |
| `PUT` | `/api/v1/incidents/{id}/postmortem` (`postmortem`, `published`) | `incidents.manage` |
| `GET` | `/api/v1/notification-channels`, `/api/v1/notification-channels/{id}` | – |
| `POST` | `/api/v1/notification-channels` | `alerting.manage`, `limit:notification_channels` |
| `PUT`, `DELETE` | `/api/v1/notification-channels/{id}` | `alerting.manage` |
| `POST` | `/api/v1/notification-channels/{id}/test` (6 per minute) | `alerting.manage` |
| `GET` | `/api/v1/push/config` (whether the server can send push, and its public VAPID key) | – |
| `POST` | `/api/v1/push-subscriptions` (`endpoint`, `keys.p256dh`, `keys.auth`; idempotent per endpoint) | – |
| `DELETE` | `/api/v1/push-subscriptions/{id}` | – |
| `GET` | `/api/v1/status-pages`, `/api/v1/status-pages/{id}` | – |
| `POST` | `/api/v1/status-pages` | `status-pages.manage`, `limit:status_pages` |
| `PUT`, `DELETE` | `/api/v1/status-pages/{id}` | `status-pages.manage` |
| `PUT` | `/api/v1/status-pages/{id}/domain` (`domain`) | `status-pages.manage`, `plan.feature:status-page-custom-domain` |
| `POST` | `/api/v1/status-pages/{id}/domain/verify` (6 per minute) | `status-pages.manage`, `plan.feature:status-page-custom-domain` |
| `DELETE` | `/api/v1/status-pages/{id}/domain` | `status-pages.manage` |
| `GET` | `/api/v1/public/status-pages/{slug}` | public |
| `GET` | `/api/v1/public/status-pages/{slug}/history?page=1` (every incident, 20 per page) | public |
| `GET` | `/api/v1/public/status-pages/domains/{domain}` (active custom domains) | public |
| `GET`, `POST`, `HEAD` | `/api/v1/heartbeats/{token}` | public |
| `ANY` | `/api/v1/inbound/{token}` (30 per minute per token, 300 per IP) | public |

### Monitors

```bash
curl -X POST http://localhost/api/v1/monitors \
  -H "Authorization: Bearer <token>" -H "X-Organization-Id: <organization>" \
  -d name=Shop -d url=https://shop.example.com/health -d keyword="All systems go" -d interval_seconds=300
```

- **HTTP** monitors request `url` with `method` (`GET`, `HEAD`, `POST`, `PUT`,
  `PATCH`, `OPTIONS`), `request_headers`, `request_body` and `request_auth`
  (`basic` with `username` and `password`, or `bearer` with `token`; stored
  encrypted and never shown back). A check passes when the status equals
  `expected_status` (or is below 400 when unset), the body contains `keyword`
  (when set) and every one of the `assertions` holds: a `source` (`body`,
  `json` with a `property` path such as `$.data.items[0].status`, `header`,
  `status`, `response_time`), a `comparison` (`equals`, `not_equals`,
  `contains`, `not_contains`, `matches` for a regular expression, `less_than`,
  `greater_than`, `exists`) and a `target`. Redirects are reported, or followed
  up to 5 times with `follow_redirects`, each hop checked by the SSRF guard.
  Failed checks keep the response headers and the first 4 KB of the body
  (`response` in the checks).
- **API flow** monitors (`type=api_flow`, Pro) run 1 to 10 ordered HTTP `steps`.
  Each step has `name`, `method`, `url`, optional `headers`, `body`, `extract`,
  `assertions`, `expected_status` and `follow_redirects`. `{{name}}` values can
  be used in a later step's path, query, headers or body; the scheme and host
  stay fixed. An extraction rule has `name`, `from` (`json`, `header` or
  `body_regex`) and `path`. The flow shares one `timeout_seconds` budget, checks
  every URL and redirect with the SSRF guard, stores steps encrypted, and
  redacts extracted values from failed response headers and bodies. A failure
  names its step, and check details include `steps` with each step's status
  code, response time and result. `degraded_threshold_ms` applies to the total
  flow time.
- **TCP** monitors (`type=tcp`) open a connection to `host` and `port`, which
  must be public. **DNS** monitors (`type=dns`) resolve the `dns_record_type`
  record (`A`, `AAAA`, `CNAME`, `MX`, `TXT`, `NS`) of `host` and, with
  `dns_expected_value`, require one of the values to contain it. **Ping**
  monitors (`type=ping`) send one ICMP echo request to `host`, which must be
  public: through an unprivileged ICMP socket when the `sockets` extension is
  loaded and `net.ipv4.ping_group_range` allows the PHP user, or else through
  the `ping` executable. The type is only offered when one of them works
  (`ping_available` in `/api/v1/monitoring/usage`); `php artisan
  monitors:diagnose-ping` shows which, on the server it runs on.
- **SMTP** monitors (`type=smtp`) connect to public `host` and `port` (default
  25), read the greeting and complete an EHLO handshake. `smtp_security` accepts
  `none`, `starttls` (the default, usually port 25 or 587) and `tls` (usually
  port 465). **UDP** monitors (`type=udp`) send `udp_payload` as hex bytes to
  public `host` and `port`; with `udp_expect`, the reply must contain those hex
  bytes, and without it an ICMP error fails the check but no reply is required.
  **gRPC** monitors (`type=grpc`) call the standard health service on public
  `host` and `port`; `grpc_service` overrides the service name and `grpc_tls`
  (default `true`) selects TLS.
- **Browser** monitors (`type=browser`, Pro) run a short declarative flow in a
  separate headless Chromium service (`kule-browser-runner`). `browser_steps`
  holds at most 15 steps: `goto` (`url`), `click` (`selector`), `fill`
  (`selector`, `value`, optional `secret`), `press` (`key`, optional
  `selector`), `wait_for_text` (`text`), `expect_text` (`text`) and `expect_url`
  (`url`). Each step has an optional `name` used in failure messages. There is
  no custom-code step. Browser checks never run faster than 300 s and are
  queued on `checks-browser`; a worker for that queue is required. The type is
  only offered when `BROWSER_RUNNER_URL` is set (`browser_available` in
  `/api/v1/monitoring/usage`). A failed step reports its index and message;
  when the runner is unreachable twice the check is `unknown`, raises no
  customer alert and leaves the monitor's state unchanged. Secret fill values
  are encrypted at rest, never returned by the API and never included in logs;
  leave `value` blank on update to keep the saved one. Failed checks keep a PNG
  of the page when it is at most 200 KB: `has_screenshot` on the check and
  `GET /api/v1/monitors/{monitor}/checks/{check}/screenshot` (authenticated,
  tenant-scoped, not public) serve it for the plan's check retention.
- Monitor responses include nested `smtp`, `udp` and `grpc` objects with the
  settings of those types. `GET /api/v1/monitoring/usage` reports
  `available_types`, so the form only offers the types the plan and the server
  allow.
- **Heartbeat** monitors (`type=heartbeat`, Pro) wait for a request on their
  `heartbeat.url` every `interval_seconds`, plus `heartbeat_grace_seconds`.
  `allowed_ips` restricts the senders (addresses or CIDR ranges). A job can
  also ping `…/start` when it begins, `…/fail` when it fails, or end with
  `?exit_code=` (anything but 0 is a failure): runs are timed
  (`heartbeat.last_run`), and with `heartbeat_max_duration_seconds` a run
  still going after that long marks the monitor down.
- **Incoming alert** monitors (`type=inbound`) turn alerts posted by other
  tools into incidents. They are on every plan and count toward the `monitors`
  limit. `inbound_provider` is `sentry`, `grafana`, `datadog` or `generic`, and
  the response carries `inbound.url`, the public token URL, with the token as
  the credential. An optional `inbound_secret` is stored encrypted and only
  its presence is returned as `inbound.secret_set`. `allowed_ips` restricts the
  senders. Nothing polls these monitors: a firing alert sets the monitor down
  and opens one incident whose cause is the alert title, and a resolved alert
  clears the open incident. Repeated firing deliveries from provider retries
  do not open another incident or send another alert. Every delivery is stored
  as a check, so the uptime and the daily history count reports, not time: a
  resolution with no open incident (a successful deploy) records an up check
  without an incident or an alert. Recorded deliveries answer 202 with
  `"status": "recorded"`. A paused monitor answers 202
  without recording anything. Bodies over 256 KB are rejected with 413 before
  they are parsed, and an unknown payload shape answers 422. The adapter
  verifies the provider's signature when a secret is set: Sentry signs the raw
  body with `Sentry-Hook-Signature`, Grafana can sign it with
  `X-Grafana-Alerting-Signature`, and Grafana and Datadog can send the secret
  as `X-Kule-Secret` or as the password in HTTP basic auth. A bad signature
  answers 401. Grafana notifications may group several alerts: the monitor is
  down if any alert is firing and only goes up when all are resolved.
- **HTTPS** monitors also watch their TLS certificate: `certificate_alert_days`
  (default 14, `null` turns it off) alerts when it expires within that many
  days, then again at 7, 3 and 1 day(s) and when it expires. With
  `domain_alert_days`, the domain's registration is looked up through RDAP
  (rdap.org) once a day and alerted the same way. `certificate` and `domain`
  in the monitor show the dates, the issuer or registrar and the last error;
  the alerts go to the team's e-mails, the channels and the
  `certificate.expiring` and `domain.expiring` webhooks.
- With `degraded_threshold_ms`, a monitor whose responses are slower than
  that for `failure_threshold` consecutive checks becomes **degraded** (still
  up in the uptime, yellow on status pages), and goes back up after one fast
  check. Both changes are alerted (`monitor.degraded`,
  `monitor.performance_restored`).
- With several regions (`MONITORING_REGIONS`), the regions of a monitor
  (`regions`, all when null) take turns running its checks, and a failure is
  only recorded once a check from another region confirms it; checks record
  their `region`. `GET /api/v1/monitoring/usage` lists the regions.
- Monitors carry `tags` (lower case, up to 10; `GET /api/v1/monitors?tag=`)
  and an optional `slo_target` (90–99.999%): the monitor's stats then include
  `slo`, the error budget of the last 30 days (allowed and actual downtime,
  from its incidents).
- A monitor goes **down** after `failure_threshold` consecutive failed checks,
  which opens an incident. One successful check brings it **up** again and
  resolves the incident.
- **Dependencies:** with `parent_monitor_id` (up to 5 levels, no loops), an
  outage that starts while a monitor up the chain is down alerts nobody: the
  incident shows `suppressed_reason: dependency` and the monitor that explains
  it. If the monitor is still down 5 minutes after the parent recovered, the
  outage is alerted then.
- **Flapping:** a monitor with 3 incidents within 30 minutes alerts once
  (`monitor.flapping`) and its next outages stay quiet
  (`suppressed_reason: flapping`, `flapping_since` on the monitor) until it
  holds a state for 30 minutes: then `monitor.stable` if it is up, or the
  outage is alerted if it is down. Status page subscribers are not told about
  outages while their monitor flaps.
- **Slowdowns:** with `slowdown_alerts`, a monitor whose last hour averaged at
  least twice the 7 days before (and 200 ms more) alerts `monitor.slowdown`,
  at most every 6 hours (`monitors:detect-slowdowns`, hourly).

### Maintenance windows

A maintenance window (`title`, `description`, `starts_at`, `ends_at`, up to 31
days, and `monitor_ids`) is planned work: while it runs, its monitors are not
checked, so they neither alert nor lose uptime, and checks resume when it
ends. Status pages announce it 7 days ahead, show its monitors as
`maintenance` while it runs and the page as `maintenance` when nothing is
down. Certificate and domain alerts still go out.

### Notification channels

Besides the e-mails to the team (owner, admins and members with
`incidents.manage`, unless `notification_preferences.email` is off), alerts go
to notification channels:

| `type` | `config` | Plan |
|--------|----------|------|
| `email` | `addresses` (up to 10), e.g. a shared operations inbox | all |
| `slack` | `webhook_url` (`hooks.slack.com`) | all |
| `discord` | `webhook_url` (`discord.com/api/webhooks/…`) | all |
| `teams` | `webhook_url` of a Teams workflow (`*.webhook.office.com`, `*.logic.azure.com`, `*.powerplatform.com`) | all |
| `google_chat` | `webhook_url` (`chat.googleapis.com`) | all |
| `telegram` | `bot_token` and `chat_id` (a number or `@channel`) | all |
| `pagerduty` | `routing_key` of an Events API v2 integration | Pro |
| `opsgenie` | `api_key` and `region` (`us`, `eu`) | Pro |
| `sms` | the organization's own Twilio `account_sid`, `auth_token`, `from` and `to` (up to 5 numbers) | Pro |
| `voice` | the same Twilio settings; `from` must be a Twilio phone number | Pro |
| `push` | `user_ids` (optional, up to 20 members; empty follows the people who manage incidents) | all |

- A monitor sends its alerts to the channels in its `notification_channel_ids`;
  when it picks none, to the organization's default channels (`is_default`).
- `events` limits what a channel receives (`monitor.down`, `monitor.up`, …;
  all when null).
- The configuration is stored encrypted and never shown in full: webhook URLs
  keep their host, tokens their last four characters. An update may send a
  partial `config`; the keys it leaves out are kept.
- Alerts are written in the organization's language and delivered by a queued
  job, retried twice. `last_delivery` shows the outcome of the latest one, and
  `POST …/test` sends a test alert at once (PagerDuty and Opsgenie tests are
  resolved right away).
- PagerDuty and Opsgenie incidents are opened by `monitor.down` and resolved
  by `monitor.up`, grouped by the incident's id.
- Voice channels call each number and read the alert's summary twice, in the
  organization's language. Only `monitor.down`, `incident.escalated` and test
  alerts ring a phone; warnings and recoveries are skipped.
- Web push sends native notifications through the frontend PWA: the browser
  installs the app (the manifest and `/sw.js` service worker), then the
  notification settings turn alerts on per device, which stores the browser's
  subscription (`POST /api/v1/push-subscriptions`). Endpoints and keys are
  credentials: stored encrypted, never shown back. A gone subscription (404
  or 410 from the push service) is dropped on the spot, and one working
  device is enough for a delivery to count. iOS only delivers push to an app
  installed on the home screen; the settings say so there. The notification
  carries the incident and the same Acknowledge action as the e-mails.
- `quiet_hours` (`{"start": "22:00", "end": "08:00", "timezone": …}`, the
  organization's time zone when left out) holds back everything but critical
  alerts (`monitor.down`, `incident.escalated`) and tests during those hours.
- Outage and escalation alerts carry an **Acknowledge** link (a button in
  Slack, Telegram and Teams). It opens a frontend page that acknowledges the
  incident without signing in, through
  `/api/v1/public/incident-acknowledgements/{token}`; the token is signed with
  the application key and only works while the incident is open and
  unacknowledged.

### On call and escalation

An **on-call schedule** rotates `participants` (members of the organization)
in daily or weekly shifts from `starts_at`; it shows the current shift and the
next three. An **escalation policy** has up to five `steps`, each with a
`delay_minutes` from the start of the incident and the `channel_ids`,
`user_ids` and `schedule_ids` (whoever is on call) to notify. A monitor uses
one with `escalation_policy_id`; `incidents:escalate` (every minute) notifies
each step once while the incident is open and unacknowledged, and stops as
soon as someone acknowledges it.

An **override** puts another member on call from `starts_at` to `ends_at`
(up to 90 days; overrides of a schedule cannot overlap), for a day off or a
swap. The schedule's `shifts` show the overrides in place (`override_id`) and
`overrides` lists the ones running or ahead.

### Incidents

An incident can be given a `title`, shown instead of the monitor's name. The
team keeps visitors informed by posting **updates** on it: a `status`
(`investigating`, `identified`, `monitoring` or `resolved`) and a `message` of
up to 5,000 characters. Updates can be posted on open and resolved incidents,
edited and deleted; `GET /api/v1/incidents/{id}` lists them newest first. A
**postmortem** (Markdown) can be written on any incident and, once it is
resolved, published on the status pages with it. The
status of an update is what the team says: the incident itself is still
resolved by the monitor coming back up.

### Status pages

A status page shows the chosen monitors in order, with their status, 30-day
uptime and daily history, and the open and recently resolved incidents with
their title and updates. Visitors never see URLs, error messages or
identifiers of the checks.
Branding (`logo_url`, `accent_color`) needs a Pro plan, and is shown once the
organization turned the `custom_branding` flag on.

#### Groups, passwords, subscribers and badges

- `groups` (`[{"name": "Backend", "monitor_ids": [...]}]`) can replace
  `monitor_ids` to show monitors under headings; each public monitor carries
  its `group`.
- On Pro, a `password` makes the page private: the public endpoints answer
  `401` with `password_required` until `POST
  /api/v1/public/status-pages/{slug}/unlock` exchanges the password for a token,
  sent back in `X-Status-Page-Token`. Changing the password revokes the
  tokens; `null` opens the page again. Private pages have no badges.
- On Pro, visitors subscribe by e-mail (`POST
  /api/v1/public/status-pages/{slug}/subscribers`), confirm through the e-mailed
  link (`POST /api/v1/public/status-page-subscriptions/{token}/confirm`) and
  unsubscribe from any e-mail (`DELETE …/status-page-subscriptions/{token}`).
  Confirmed subscribers are e-mailed when an incident starts, is updated or is
  resolved, and when maintenance is scheduled, in the page's language.
  `GET /api/v1/status-pages/{id}/subscribers` lists them. Visitors can also
  subscribe a Slack webhook (`channel: slack`, `hooks.slack.com`) or any HTTPS
  webhook (`channel: webhook`, a JSON `status_page.update` event with an
  `unsubscribe_url`) with `webhook_url`; those are subscribed at once.
- `language` (`en`, `tr`; null for the organization's) is the language of the
  page and of its subscriber messages.
- `GET /api/v1/public/status-pages/{slug}/history` pages through every
  incident of the page.
- `GET /api/v1/public/status-pages/{slug}/badge.svg` is an SVG badge of the
  overall status; `?monitor=<id>` shows a monitor's status, `&metric=uptime`
  its 30-day uptime, and `label` replaces the text on the left.

#### Custom domains

On Pro, a page can also be served on the organization's own domain, one per
page. Only subdomains are accepted (`status.example.com`): an apex domain
cannot be a CNAME. The domain is normalized (lower case, punycode), must be
unique across organizations and cannot be one of the product's own domains.
`custom_domain.dns_records` lists what the customer creates:

| Record | Name | Value | Purpose |
|--------|------|-------|---------|
| `TXT` | `_kule-challenge.status.example.com` | the page's token | Proves ownership, so a domain left pointing at us cannot be claimed by another organization |
| `CNAME` | `status.example.com` | `STATUS_PAGE_DOMAIN_CNAME_TARGET` | Routes the domain to the frontend |
| any | | | Records the hosting provider asks for, if any |

The domain moves through these `custom_domain.status` values:

1. `pending`: waiting for the TXT record.
2. `provisioning`: ownership proven; the domain is added at the hosting provider, which routes it and issues its certificate.
3. `active`: the page is served on the domain, and `public_url` points to it.
4. `failed`: a step did not complete within `STATUS_PAGE_DOMAIN_VERIFICATION_HOURS`, or the provider refused the domain. `error` says why; verifying or setting the same domain again retries it with the same token.
5. `suspended`: the plan lost the feature.

`status-pages:check-domains` checks pending and provisioning domains every
five minutes; `POST …/domain/verify` checks one at once. Removing the domain,
deleting the page or the organization releases the domain at the provider and
frees it for others.

The frontend serves `GET /api/v1/public/status-pages/domains/{domain}` on
requests for hosts other than its own. The public page names its active
custom domain (`custom_domain`), so the slug address can declare it canonical.

## Background processing

The module schedules its own commands; run the boilerplate's scheduler and
queue worker as usual. Browser monitors need a second worker for the
`checks-browser` queue, so a slow page never delays HTTP checks.

| Command | Schedule | Purpose |
|---------|----------|---------|
| `monitors:dispatch` | every minute | Queues a `CheckMonitorJob` for every due monitor and meters the requests |
| `monitors:prune-checks` | daily | Deletes check results older than the plan's retention (the paid plan's while its subscription is past due) |
| `incidents:escalate` | every minute | Notifies the due steps of escalation policies |
| `monitors:weekly-reports` | hourly | E-mails the weekly summary on Monday at 8:00 in the organization's timezone, to organizations that turned `weekly_report` on (`PUT /api/v1/monitoring/settings`) |
| `incidents:review-suppressed` | every five minutes | Alerts the outages held back by a dependency or flapping once that no longer explains them |
| `monitors:detect-slowdowns` | hourly | Alerts monitors with `slowdown_alerts` that are much slower than usual |
| `monitors:check-expirations` | hourly | Queues a `CheckExpirationsJob` for HTTPS monitors: certificates are read every six hours, domains once a day |
| `status-pages:check-domains` | every five minutes | Queues a `CheckCustomDomainJob` for every custom domain waiting for its DNS records |

## Configuration

| Variable | Default | Description |
|----------|---------|-------------|
| `MONITORING_USER_AGENT` | `Kule/1.0 (+https://kule.watch)` | User agent of check requests |
| `MONITORING_REGIONS` | – | Regions checks run from, as `id=Name` pairs (`eu=Europe (Frankfurt),us=United States (Virginia)`); each one needs a worker for its `checks-<id>` queue deployed there. Empty: one region, the default queue |
| `MONITORING_PING_SOCKETS` | `true` | Ping through unprivileged ICMP sockets (the `sockets` extension) when the server allows them |
| `MONITORING_PING_BINARY` | `ping` | The ping executable, used when ICMP sockets are not available; empty turns it off |
| `BROWSER_RUNNER_URL` | – | Internal URL of `kule-browser-runner` (`POST /run`); empty hides browser monitors |
| `BROWSER_RUNNER_TOKEN` | – | Bearer token shared with the runner; compared in constant time, never sent to customers |
| `MONITORING_DISPATCH_BATCH_SIZE` | `500` | Monitors queued per scheduler run |
| `MONITORING_STATUS_PAGE_CACHE_SECONDS` | `30` | Cache lifetime of public status pages; status changes show at once, uptime figures can be this old |
| `WEBPUSH_VAPID_PUBLIC_KEY`, `WEBPUSH_VAPID_PRIVATE_KEY` | – | The VAPID pair web push messages are signed with; `php artisan webpush:keys` generates one. Without them push is hidden in the app and refused by the API |
| `WEBPUSH_SUBJECT` | `mailto:alerts@kule.watch` | The contact the push service reports about the sender |
| `STATUS_PAGE_DOMAIN_PROVISIONER` | `none` | `laravel_cloud` adds custom domains to the frontend's Laravel Cloud environment; `none` leaves routing and certificates to the infrastructure (e.g. a reverse proxy with on-demand TLS) |
| `STATUS_PAGE_DOMAIN_CNAME_TARGET` | host of `FRONTEND_URL` | Where customers point their domain |
| `STATUS_PAGE_DOMAIN_CHALLENGE_PREFIX` | `_kule-challenge` | Name of the ownership TXT record, before the domain |
| `STATUS_PAGE_RESERVED_DOMAINS` | `kule.watch` | Comma-separated domains that cannot be claimed, with their subdomains (the hosts of `APP_URL` and `FRONTEND_URL` always are) |
| `STATUS_PAGE_DOMAIN_VERIFICATION_HOURS` | `72` | Time each step of a custom domain may take before it fails |
| `LARAVEL_CLOUD_API_TOKEN` | – | Laravel Cloud API token, for the `laravel_cloud` provisioner |
| `LARAVEL_CLOUD_ENVIRONMENT_ID` | – | The frontend's Laravel Cloud environment, which receives the custom domains |
| `LARAVEL_CLOUD_API_URL` | `https://cloud.laravel.com/api` | Laravel Cloud API |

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
5. For custom domains, set `STATUS_PAGE_DOMAIN_PROVISIONER=laravel_cloud`, a
   Laravel Cloud API token and the frontend environment's id, and
   `STATUS_PAGE_DOMAIN_CNAME_TARGET` to a hostname of the frontend
   environment. Laravel Cloud limits the custom domains per environment by
   plan (Business: 200) and bills the ones above the included amount.

## AI incident summaries

Pro organizations can draft an incident summary and postmortem from the incident's
own data through `POST /api/v1/incidents/{id}/postmortem/draft`. The draft is
returned only and is never published until it is saved through the postmortem
endpoint. The feature needs `ANTHROPIC_API_KEY` (and optionally `AI_MODEL`,
default `claude-sonnet-5-5`); it is disabled entirely when the key is empty.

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
