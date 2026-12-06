# Changelog

All notable changes to this project are documented in this file.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

### Changed
- English only for now, like the web app: `APP_SUPPORTED_LOCALES` defaults to `en`. A language saved on a user, an organization or a status page that is no longer offered is kept, but e-mails, alerts, status pages and their feeds and subscriber updates use `APP_LOCALE` instead, so accounts saved as Turkish stop receiving Turkish e-mails. `en,tr` turns Turkish back on.

### Fixed
- Sign-in hardening from the boilerplate: single-use challenges, OAuth states and e-mailed codes are taken atomically; five wrong TOTP codes stop TOTP counting as an identity proof for 15 minutes; link tickets no longer carry e-mail addresses or names; linking verifies only the provider's own address; a second account of an already linked provider is refused up front; taking over a never-verified account is one locked transaction; races, over-long passkey ids and identities of deleted accounts answer 422 instead of 500; and the sign-in methods migration can be rolled back.

### Added
- Sign in with Google, GitHub or a passkey, taken from the boilerplate ([boilerplate#54](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/54)): accounts without a password, linking a provider to an existing account after a proof, passkey sign-in that skips the 2FA code, an identity confirmation for sensitive actions, and `GET /api/v1/auth/sign-in-methods`. Needs the OAuth apps and `WEBAUTHN_*` keys in production (see the pull request). Passkey options (`POST /api/v1/auth/passkeys/assertion-options`) have their own `passkey-options` limit of 30 a minute per address, since the login page asks for them on every visit.
- Web push / PWA alerts: `push` notification channels deliver native notifications to the phones and browsers that installed the frontend app and turned alerts on. `GET /api/v1/push/config` tells the frontend whether the server can send push (push is hidden and refused without the `WEBPUSH_VAPID_*` key pair; `php artisan webpush:keys` generates one), `POST /api/v1/push-subscriptions` stores a device (endpoint and keys encrypted, idempotent per endpoint), and `DELETE /api/v1/push-subscriptions/{id}` drops one. A gone subscription (HTTP 404 or 410) is removed on the spot; the notification carries the incident link and an Acknowledge action through the existing signed link. Available on every plan.
- Incoming alert monitors (`type=inbound`): paste the monitor's token URL into Sentry, Grafana, Datadog or any webhook sender and its alerts open and resolve Kule incidents, so on-call, escalation, status pages and SLA work for them too. The provider is chosen on the form, an optional shared secret verifies signed webhooks (Sentry's `Sentry-Hook-Signature`, Grafana's `X-Grafana-Alerting-Signature`, or `X-Kule-Secret` and basic auth for Grafana and Datadog), and the secret is write-only. The detail page copies the URL and shows short setup steps per provider. Bodies over 256 KB are rejected with 413, duplicate firing alerts are idempotent, and resolutions without an open incident are no-ops.
- Pro multi-step API checks (`type=api_flow`): up to 10 ordered HTTP requests pass extracted `{{variable}}` values into later steps, share one total timeout, check every URL and redirect for SSRF, encrypt step headers and bodies, redact extracted secrets from failed responses, and name the failing step. The web app has a step builder and check details show per-step status and timing.
- Browser checks (Pro): monitors run a list of declarative steps (go to, click, fill, press, wait for text, expect text, expect URL) in a separate headless Chromium container, with a 300 s interval floor, three monitors on Pro, a dedicated `checks-browser` queue and a private screenshot of each failed check. Secret fill values are write-only, page navigation is restricted to public addresses, and an unreachable runner records an `unknown` check instead of opening a customer incident. The web form edits the steps, hides the type when no runner is configured, and shows the screenshot and failing step of a failed check.
- SMTP, UDP and gRPC monitors in the API and the web form. SMTP reads the banner and completes an EHLO handshake with optional STARTTLS or TLS, UDP sends hex payloads and can check hex replies, and gRPC calls the standard health service. Monitor responses expose their settings, and `GET /api/v1/monitoring/usage` reports `available_types` so the form only offers types the plan and server allow.
- A preview of paid plan changes, taken from [boilerplate#47](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/47): `POST /api/v1/subscriptions/preview` tells what moving the paid subscription to another paid plan charges at once, without changing anything. A Pro customer who switched from monthly to yearly was charged on one click, with no warning: the change charges the payment method on file with no checkout page. The plans page now asks first and shows the amount.
- Polar billing, taken from [boilerplate#46](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/46): `BILLING_PROVIDER=polar` bills the paid plans with Polar, through its HTTP API pinned to `POLAR_API_VERSION` (`2026-10`). Polar subscriptions are kept in the new `polar_subscriptions` table and synced by `POST /polar/webhook`; plans get `polar_product_id`. Stripe and Paddle are unchanged, and the product still bills with the provider set in `BILLING_PROVIDER`.
- A payment grace period, from [boilerplate#43](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/43): when a renewal payment fails, the subscription keeps its plan for `BILLING_PAST_DUE_GRACE_DAYS` (7 by default) while Stripe or Paddle retries the payment. Before, the first failed payment put the organization on the free limits: monitors above 3 were paused and the daily pruning deleted every check older than 7 days. `subscriptions:end-payment-grace` (hourly) applies the free limits once the period is over, and `GET /api/v1/subscriptions` returns `past_due_at`, `on_payment_grace_period` and `payment_grace_ends_at`, and keeps returning the unpaid subscription after the grace period instead of a 404.
- `monitors:prune-checks` keeps the retention of the plan an organization is paying for while its subscription is past due, even after the grace period: check history is only deleted down to the free plan's 7 days once the subscription has ended.
- The API host serves a product page at `/` (what Kule does, the plans and their prices, the merchant of record, links to the policies and contact) instead of a 404, and the Paddle checkout page shows the product and the policy links around the checkout. Paddle's website review requires every domain the checkout runs on to serve the real product. `SITE_URL` and `SITE_CONTACT_EMAIL` set the links.
- Paddle billing through Laravel Cashier Paddle, next to Stripe through Laravel Cashier (boilerplate#33). `BILLING_PROVIDER` picks the provider (`stripe` by default). Paddle subscriptions are kept in the new `paddle_*` tables; `POST /paddle/webhook` keeps them in sync and `GET /paddle/checkout` is the default payment link that opens Paddle Checkout. Plans get `paddle_price_id` and `paddle_trial_price_id`, since Paddle sets trials on prices.
- Ping monitors also work without the `ping` executable: through an unprivileged ICMP socket when the `sockets` extension is loaded (`MONITORING_PING_SOCKETS`). The executable is also looked for in the standard directories, since PHP-FPM clears `PATH`. `php artisan monitors:diagnose-ping` shows how the server can ping.
- Monitor dependencies (`parent_monitor_id`): outages explained by a parent that is down alert nobody, and are alerted if they outlast it (`incidents:review-suppressed`).
- Flapping: 3 outages within 30 minutes alert once (`monitor.flapping`), then the monitor stays quiet until it holds a state for 30 minutes (`monitor.stable`, or the outage is alerted).
- Quiet hours per notification channel (`quiet_hours`): only critical alerts go through during them.
- Acknowledge links in outage and escalation alerts (buttons in Slack, Telegram and Teams), through `/api/v1/public/incident-acknowledgements/{token}`.
- Heartbeat runs: `/start`, `/fail` and `?exit_code=` pings, run durations, and `heartbeat_max_duration_seconds` for runs that take too long.
- `GET /api/v1/monitors/{id}/performance`: p50, p95 and p99 response times per hour, 6 hours or day, per region; `slowdown_alerts` alerts `monitor.slowdown` when the last hour is much slower than the week before.
- Status pages: incident history (`/api/v1/public/status-pages/{slug}/history`), a `language` per page, and Slack or webhook subscribers.
- Ping monitors (`type=ping`, `host`): one ICMP echo request per check through the server's `ping` executable (`MONITORING_PING_BINARY`), offered only when it is found (`ping_available` in the monitoring usage).
- Voice call channels (`type=voice`, Pro): Twilio calls each number and reads outages and escalations out in the organization's language.
- On-call overrides: `POST /api/v1/on-call-schedules/{id}/overrides` puts another member on call for a while, `DELETE …/overrides/{override}` removes one; the schedule's shifts show them in place and escalations page the person covering.
- Monitor tags and SLO targets with a 30-day error budget, bulk actions (`/api/v1/monitors/bulk`), import from CSV or UptimeRobot (`/api/v1/monitors/import`), the monthly SLA report (`/api/v1/reports/sla`, JSON or CSV) and an opt-in weekly summary e-mail.
- Status pages: monitor groups, password protection (Pro, `status-page-private`), e-mail subscribers with double opt-in for incidents, updates and maintenance (Pro, `status-page-subscribers`), and SVG status and uptime badges.
- On-call schedules and escalation policies: unacknowledged incidents notify channels, people and whoever is on call step by step (`incidents:escalate`, every minute); acknowledging stops it.
- Postmortems: `PUT /api/v1/incidents/{id}/postmortem` writes one and publishes it with the resolved incident on status pages.
- AI incident summary (Pro, `ai-incident-summary`): `POST /api/v1/incidents/{id}/postmortem/draft` returns an editable summary and postmortem draft built from the incident's own data, generated with Claude. Nothing is published until it is saved through the postmortem endpoint. Requires `ANTHROPIC_API_KEY`.
- Multi-region checks: `MONITORING_REGIONS` lists regions with their own `checks-<id>` queues, monitors pick theirs with `regions`, and failures are confirmed from a second region before they count.
- TCP monitors (`type=tcp`, `host`, `port`) and DNS monitors (`type=dns`, `host`, `dns_record_type`, `dns_expected_value`).
- HTTP monitors send custom headers, a body and basic or bearer authentication, can follow redirects (each hop SSRF-checked) and check `assertions` on the body, JSON values, headers, status and response time; `PUT`, `PATCH` and `OPTIONS` are allowed. Failed checks keep the response headers and the start of the body.
- Maintenance windows (`/api/v1/maintenance-windows`): their monitors are not checked and do not alert while they run, and status pages announce them a week ahead and show `maintenance`.
- Degraded monitors: `degraded_threshold_ms` turns slow responses into a `degraded` status, alerted by e-mail, channels and the `monitor.degraded` and `monitor.performance_restored` webhooks; status pages show `degraded_performance`.
- Certificate and domain expiry alerts for HTTPS monitors: `certificate_alert_days` (default 14) and `domain_alert_days` (RDAP lookup) alert ahead of the date and again at 7, 3 and 1 day(s), by e-mail, channels and the `certificate.expiring` and `domain.expiring` webhooks. `monitors:check-expirations` runs hourly.
- Notification channels: alerts can go to e-mail lists, Slack, Discord, Microsoft Teams, Google Chat and Telegram, and on Pro to PagerDuty, Opsgenie and SMS (Twilio). `GET`, `POST /api/v1/notification-channels`, `GET`, `PUT`, `DELETE /api/v1/notification-channels/{id}` and `POST …/{id}/test` manage them with the new `alerting.manage` permission. Monitors pick their channels with `notification_channel_ids`, or use the default ones. Credentials are stored encrypted and shown masked; the plan limit is `notification_channels` (Free 3, Pro 25) and the Pro feature `advanced-alert-channels`.
- Custom domains for status pages (Pro): `PUT /api/v1/status-pages/{id}/domain` sets one per page, `POST …/domain/verify` checks it at once and `DELETE …/domain` removes it. Ownership is proven with a TXT record, then the domain is added to the frontend's Laravel Cloud environment (`STATUS_PAGE_DOMAIN_PROVISIONER=laravel_cloud`), which routes it and issues its certificate; `status-pages:check-domains` checks waiting domains every five minutes. `GET /api/v1/public/status-pages/domains/{domain}` serves the page on its domain, the plan feature is `status-page-custom-domain`, and a downgrade suspends the domains until an upgrade.
- The billing fixes of [boilerplate#26](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/26):
  - Paid plans now change in place, prorated.
  - A downgrade to Free takes effect at the end of the paid period, and the free plan takes over when a paid subscription ends.
  - `POST /api/v1/subscriptions/portal` opens the Stripe Customer Portal.
  - Production refuses unsigned Stripe webhooks.
  - `subscription_items` gets the meter columns Cashier 16 needs to swap prices.
- Incidents can be renamed (`PUT /api/v1/incidents/{id}` with `title`); the title is shown instead of the monitor's name, `null` goes back to it.
- Incident updates: `POST /api/v1/incidents/{id}/updates` posts a status (`investigating`, `identified`, `monitoring`, `resolved`) and a message, `PUT` and `DELETE /api/v1/incidents/{id}/updates/{update}` fix or remove one. `GET /api/v1/incidents/{id}` lists them, and the public status pages show each incident's title and updates, refreshed at once. They need the `incidents.manage` permission and are part of the author's GDPR export.

### Changed
- The application reads subscriptions through the `BillingSubscription` contract and talks to the payment provider through `BillingGateway` (boilerplate#33). `Organization::activeSubscription()` prefers the paid subscription over the free plan. `GET /api/v1/subscriptions` returns the `provider` (`local`, `stripe` or `paddle`); `stripe_status` and `stripe_price` are null for Paddle subscriptions.
- `BILLING_PAID_PLANS_ENABLED` replaces `STRIPE_PAID_PLANS_ENABLED`, which still works, and applies to either provider. `subscriptions:grant-plan` refuses organizations that pay through Paddle too, and `users:list` shows their plan.
- From [boilerplate#27](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/27): `POST /api/v1/subscriptions` grants the plan's trial unless the request sends `use_trial: false`. The Pro trial was never granted, because the frontend left `use_trial` out.
- E-mails carry the new Kule brand: the bar-tower symbol (`public/images/email/logo.png`) and the "kule." wordmark with its green full stop, as in the web app.
- E-mails carry the Kule design: the logo and name in the header, the web app's palette (near-black buttons, rounded card, neutral greys) and a translated footer. The header and footer link to `FRONTEND_URL` instead of the API. The templates are in `resources/views/vendor/mail`, the logo in `public/images/email`.
- The product is named Kule (kule.watch). `.env.example` sets `APP_NAME` (used by e-mails) and `WEBHOOKS_USER_AGENT`, and uptime checks identify themselves as `Kule/1.0 (+https://kule.watch)`, so the owners of monitored sites can see where the requests come from.

### Removed
- The deploy job of the CI workflow (a Laravel Cloud deploy hook). Laravel Cloud deploys on push by itself, and an application built on the boilerplate has its own deployment.

### Security
- The public API host (`API_HOST`) answers only the payment provider webhooks (`/paddle/webhook`, `/stripe/webhook`, `/polar/webhook`) the heartbeat pings (`/api/v1/heartbeats/*`) and the `/up` health check; every other path, the product page at `/` included, is a 404. Browsers never called it: the frontend reaches the API over the internal network. Before, the whole API, its sign-in and sign-up endpoints and the product page were open on it to anyone.
- Authorization was missing: organization-wide actions are now restricted to admins and owners (`tenant.role` middleware), and deleting an organization to its owner.
- A member of one organization could act on another organization by changing the `{organization}` URL parameter. The parameter must now match `X-Organization-Id`.
- Webhooks and audit logs of other organizations could be read, updated or deleted by id. They are now scoped to the current tenant.
- Organization responses serialized raw user models, which included two-factor secrets and recovery codes. They are now always rendered through `UserResource`.
- Confirming 2FA succeeded with an invalid code. Invalid codes are now rejected.
- The TOTP time window was ignored. Codes are now compared in constant time and cannot be replayed.
- The owner role could be assigned through invitations, member management or role assignment. This is no longer possible.
- Webhook URLs could target internal networks (SSRF). Private and reserved addresses are now refused at creation and at delivery time.
- Added brute-force throttling on login, registration, password reset and the 2FA challenge.
- Disabling 2FA and immediate GDPR deletion now require the current password.
- Destructive GDPR actions no longer use `GET`.
- Audit logs redact sensitive keys at any depth and no longer store query strings.
- Updated dependencies with published security advisories (Laravel framework, Guzzle, league/commonmark, Symfony components, PHPUnit). `firebase/php-jwt` was moved to `^7.0`; the 2FA signing key already satisfies its 256-bit minimum.

### Fixed
- The welcome e-mail linked to `<FRONTEND_URL>/docs`, a page most frontends do not have. It now links to `DOCS_URL`, and leaves the link out when it is empty. Its dashboard link falls back to `APP_URL` like the other e-mails.
- The "request deletion" and "cancel deletion" GDPR endpoints were swapped. The GDPR delete flow called relations that do not exist.
- Updating an organization deactivated it and wiped omitted fields. Updates are now partial.
- `GET /audit-logs` and `GET /audit-logs/events` always failed with a 500 error.
- Webhook deliveries with 4xx/5xx responses were recorded as successful, and failed deliveries were never retried.
- Stripe `customer.subscription.deleted` events were never matched. Cashier's default webhook route shadowed the custom controller.
- Plans are now kept in sync on Stripe price changes. Trials can no longer be reused.
- The `subscriptions:trial-ending` command was scheduled but never registered. Trial "days remaining" was negative.
- Unlimited (`-1`) plans were throttled after the first request. Subscriptions without a plan caused a TypeError.
- Payment-failed notifications queried a column that does not exist and needed a missing `notifications` table.
- `last_login_at` was never persisted.
- Expired invitations blocked new ones. Answered invitations were turned into "expired".
- Global roles were invisible inside a tenant, which broke the owner/admin checks. Tenant "default" roles could leak to other tenants on registration.
- Stripe `customer.subscription.updated` events for `incomplete_expired` subscriptions crashed with a TypeError, so Stripe kept retrying them.
- Payment-succeeded/failed and subscription-upgraded notification listeners were never registered. `SubscriptionUpgraded` was never dispatched.
- Subscription payments were notified twice (once for the `invoice.*` event and once for the `payment_intent.*` event).
- Accepting an expired invitation did not persist its "expired" status: the update was rolled back with the transaction.
- A stale `Authorization` header turned the 2FA challenge into a 302 redirect.
- 2FA challenge tokens are now validated against the application clock.
- Webhook and audit event searches are case-insensitive on every database.
- Placeholder `broadcastOn()` methods were removed from events that are not broadcastable.
- Feature routes skipped the `api` middleware group. Malformed UUIDs caused database errors instead of 404 responses.
- Error responses could use an invalid HTTP status code (`0`). Unbounded `per_page` values were accepted.
- An organization created while no free plan existed (the plan catalogue not seeded yet) was left without a plan, silently. A warning is now logged, and `php artisan subscriptions:assign-free-plan` puts such organizations on the free plan. A failed free-plan subscription can no longer abort the registration's transaction.

### Added
- Logout, password reset, e-mail verification and change-password endpoints.
- Endpoint to regenerate recovery codes.
- Outgoing webhooks for domain events, with signed payloads, wildcard subscriptions, retries and delivery filters.
- Database seeders for the system roles and a default plan catalogue.
- Configuration files for webhooks, GDPR and auditing.
- LICENSE, CONTRIBUTING, SECURITY, Code of Conduct, issue and PR templates, Dependabot configuration.
- Regression tests for tenant isolation, authentication flows, GDPR, webhooks and rate limiting.
- Tests for previously uncovered code, mainly billing: Stripe webhooks, checkout, cancellation, limits, usage, notifications and the trial-ending command.
- End-to-end flow tests:
  - onboarding and invitations,
  - the 2FA lifecycle,
  - password recovery,
  - the billing lifecycle,
  - GDPR erasure,
  - webhook delivery.
- Coverage now measures `app/` too and excludes test files. CI enforces a minimum of 90%; local line coverage is 98.5%.
- Permissions are now enforced: `tenant.permission:<slug>` middleware and `Organization::userHasPermission()`. Until now, permissions attached to roles had no effect.
- `UsageTracker::registerCounter()` lets applications count their own plan-limited resources. Until now, `limit:<resource>` never blocked anything but `users` and `api_calls`, and the usage summary reported 0 for other resources.
- Applications can add their own sections to the GDPR export (`ExportsUserData` contributors tagged `UserDataExporter::CONTRIBUTORS`).
- GDPR erasure now raises `OrganizationDeleted` for the organizations it deletes, like `DELETE /organizations/{id}`. Listeners never saw those deletions before.
- `plan.feature:<feature>` middleware, which requires a feature of the organization's plan.
- The organization feature flags are listed in `config/settings.php`, so applications can add their own. They were hard-coded to `advanced_analytics`, `api_access` and `custom_branding`.
- `AuditLogger::log()` and `action()` accept an `organizationId`, to audit events outside a tenant request (queued jobs, scheduled commands). They could only use the current tenant.
- `CacheService::forget()` removes a value stored with `remember()`. Only the fixed `clear*()` methods existed.
- The thresholds of `security.check` are configurable (`config/security.php`), and a route can allow more requests per minute (`security.check:600`) or disable the rate check (`security.check:0`). The defaults keep the previous values, except that the request rate now trips above 100 requests per minute as documented, instead of above 101.
- `ResourceLimits::registerDefault()` sets the limit of a resource whose plan does not define one. Such resources were unlimited.
- `PlanSeeder::extend()` adds limits and features to the seeded plans, and `DatabaseSeeder` runs the seeders tagged `DatabaseSeeder::MODULE_SEEDERS`, so modules no longer edit the core seeders.
- `GET /api/v1/webhooks/events` lists the events webhooks can subscribe to (`config('webhooks.events')`).
- `TenantContext::runAs()` and `runWithoutTenant()` run code for another tenant, or none, and restore the previous one.
- The SSRF guard moved to `Infrastructure\Security` (`UrlGuard`, `SafeUrl` rule) so any feature requesting user-supplied URLs can use it, with a neutral setting: `SECURITY_ALLOW_PRIVATE_URLS`. `WebhookUrlGuard`, `SafeWebhookUrl` and `WEBHOOKS_ALLOW_PRIVATE_URLS` still work and are deprecated.
- `IpWhitelist::allows()` and the `IpOrCidr` rule match and validate IP allow-lists stored with application data. `ip.whitelist` only takes lists written in the route.
- `OrganizationSubscriptionChanged` is raised after a subscription is created, updated or canceled, with the plan now in effect, so modules can reconcile their resources after a downgrade.
- The README explains how to add a module and lists the core's extension points; CONTRIBUTING notes that Scramble resolves form request rules without a tenant.
- `OrganizationSetting::factory()` creates the production default settings instead of random preferences and flags (random ones with `randomized()`), and `userInOrganization()` uses the system roles for "owner", "admin" and "member" like production. Tests depending on random settings were flaky.
- Core tests no longer assume that no module registers limits or plan extensions; they failed in applications that do.
- `TRUSTED_PROXIES` (`config/trustedproxy.php`) lists the proxies whose `X-Forwarded-*` headers are honoured. Behind a load balancer, CDN or forwarding frontend, rate limits, IP allow-lists, `security.check` and audit logs saw the proxy's address instead of the client's.
- `PUT /api/v1/auth/profile` changes a user's name and e-mail address. A new address needs the current password and a new verification, and the previous address is told about the change. There was no way to change either.
- The API speaks the client's language (`Accept-Language`, `APP_SUPPORTED_LOCALES`), with English and Turkish included: response messages, validation errors with readable field names, framework errors, and e-mails, which use the language saved on the user (`users.locale`, set at sign-up and with `PUT /api/v1/auth/profile`). Every message was hard-coded in English.
