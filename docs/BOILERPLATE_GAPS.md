# Measuring the boilerplate

This product was built to answer one question: **can a real application be
built on laravel-saas-boilerplate without changing its core?**

**Answer: yes.** The Monitoring and StatusPage modules (20 vertical slices) use
every boilerplate module (Auth, Tenant, Acl, Subscription, Webhooks, Audit,
Compliance) and its infrastructure (tenancy, rate limiting, security
middleware, cache, HTTP helpers, Scramble). The only boilerplate file touched
is its registration point:

| File | Change |
|------|--------|
| `bootstrap/providers.php` | Registers `MonitoringServiceProvider` and `StatusPageServiceProvider` |

The full suite (the boilerplate's tests plus the product's) passes on SQLite
and PostgreSQL, above the CI coverage gate of 90%.

It was not free at first. Building the product uncovered 9 gaps where it had
to work around the core, and 10 smaller points. Every one became a backward
compatible improvement upstream, and the product now uses the core feature
instead of its workaround:

| Round | Boilerplate pull requests |
|-------|---------------------------|
| Gaps 1–9 | [#11](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/11) to [#16](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/16) |
| Smaller points | [#17](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/17) to [#20](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/20) |
| Found while building the frontend | [#21](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/21) to [#23](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/23) |
| Found in a billing review | [#26](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/26) |
| Found in the first test checkout | [#27](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/27) |
| Found in a failed payment | [#43](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/43) |
| Found in a plan switch | [#47](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/47) |

Legend: 🔴 the feature looked available but did not work for applications ·
🟠 an extension point was missing, so a workaround was needed · 🟡 friction or
documentation.

## What worked out of the box

- **Vertical slices.** A module is a service provider plus slices. `LoadsApiRoutes` puts every route in the `api` group, so audit, security headers and Scramble cover the new endpoints with no extra work.
- **Tenancy.** `BelongsToOrganizationTrait` scopes queries and fills `organization_id`. The `forOrganization()` and `withoutOrganization()` macros cover jobs and public endpoints, and the `tenant.*` middleware compose well.
- **Plans.** `limits` and `features` are free-form JSON.
- **Metering.** `UsageTracker::track()` records any resource.
- **Webhooks.** `WebhookDispatcher::dispatch()` accepts any event name. Wildcard subscriptions (`monitor.*`), signing, retries and delivery logs worked for the new events unchanged.
- **Settings.** Timezone, date and time formats and `notification_preferences.email` were used as they are.
- **ACL.** Custom roles, system permissions (`organization_id = NULL`), attaching permissions and invitations with a custom role all worked through the API.
- **Onboarding.** New organizations are subscribed to the free plan automatically.
- **Helpers.** `ApiError`, `Pagination`, `CacheService`, the JSON 404 handling and Scramble's tenant header all worked as they are.

## Gaps

| # | Gap | Workaround the product needed | Fixed upstream | What the product uses now |
|---|-----|-------------------------------|----------------|---------------------------|
| 🔴 1 | Permissions could be attached to roles but nothing checked them. | Its own permission check and `tenant.permission` middleware. | [boilerplate#11](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/11) | `tenant.permission:<slug>`, `Organization::userHasPermission()` |
| 🔴 2 | `limit:<resource>` only counted `users` and `api_calls`; other limits never blocked and the usage summary showed 0. | A counter registry and a `quota:<resource>` middleware. | [boilerplate#12](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/12) | `UsageTracker::registerCounter()`, `limit:<resource>`, `GET /api/v1/usage` |
| 🟠 3 | No route guard for plan features. | Checks in the handlers. | [boilerplate#13](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/13) | `plan.feature:<feature>` exists. The product's paid features depend on the request body (`type=heartbeat`, `branding`), so its handlers still check them. |
| 🟠 4 | The organization feature flags were a closed list. | Reusing the existing flags. | [boilerplate#13](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/13) | `config('settings.feature_flags')`. The existing flags fit, so none were added. |
| 🟠 5 | The GDPR export could not be extended. | Replacing two core handlers in the container. | [boilerplate#14](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/14) | An `ExportsUserData` contributor |
| 🟠 6 | GDPR erasure deleted organizations without `OrganizationDeleted`. | Listening to the Eloquent `deleted` event. | [boilerplate#14](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/14) | `OrganizationDeleted` |
| 🟠 7 | `AuditLogger` could not log for an organization outside a request. | Swapping `TenantContext` around each call. | [boilerplate#15](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/15) | `AuditLogger::action(..., $organizationId)` |
| 🟠 8 | `CacheService` could not forget custom keys. | A 30-second cache instead of invalidation. | [boilerplate#15](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/15) | `CacheService::forget()`: status pages are forgotten as soon as they or their monitors change. |
| 🟠 9 | `security.check` thresholds were hard-coded (100 requests per minute, one-day block). | Heartbeats left out of `security.check`, a stricter throttle on status pages. | [boilerplate#16](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/16) | `config/security.php`, `security.check:<n>`. Heartbeats stay out: even with `security.check:0`, a suspicious looking body counts towards a one-day IP block. |

## Smaller points

| Point | Problem | Fixed upstream | What the product uses now |
|-------|---------|----------------|---------------------------|
| Default limits | A plan without a limit made the resource unlimited, and a module could not supply its own default, so `quota:<resource>` had to stay. | [boilerplate#17](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/17) | `ResourceLimits::registerDefault()` with `monitoring.defaults`; `quota:` is gone. |
| Seeding | `PlanSeeder` could not be extended, and `DatabaseSeeder` needed one line per module. | [boilerplate#17](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/17) | `PlanSeeder::extend()` with `monitoring.plans`, and `MonitoringSeeder` tagged `DatabaseSeeder::MODULE_SEEDERS`. `DatabaseSeeder` is the boilerplate's again. |
| Webhook event catalogue | `config('webhooks.events')` was read by nothing. | [boilerplate#17](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/17) | `GET /api/v1/webhooks/events` lists the monitoring events. |
| System records | Creating a system permission while a tenant was set stamped the tenant on it. | [boilerplate#17](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/17) | `TenantContext::runWithoutTenant()` |
| SSRF guard name | The webhook guard and its `webhooks.allow_private_urls` setting also protected monitors. | [boilerplate#18](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/18) | `UrlGuard`, the `SafeUrl` rule and `security.allow_private_urls` (`Infrastructure\Security`) |
| `ip.whitelist` | Only took IPs written in the route, so the per-monitor allow-list reimplemented the matching and its validation. | [boilerplate#18](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/18) | `IpWhitelist::allows()` and the `IpOrCidr` rule |
| Plan downgrades | Nothing told modules that a plan changed, so resources above a new, lower limit kept running. | [boilerplate#19](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/19) | `OrganizationSubscriptionChanged`: see below. |
| Registration | How a module registers route patterns, middleware aliases and schedules was not documented. | [boilerplate#20](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/20) | README "Adding your own module" |
| Scramble | Form request rules are resolved without a tenant; a failing query there aborts the PostgreSQL test transaction. | [boilerplate#20](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/20) | CONTRIBUTING note. The product's rules already cope with it. |
| Test fixtures | `OrganizationSettingFactory` randomized preferences and flags (flaky tests), and `userInOrganization()` created organization-scoped "owner"/"admin" roles. Core tests also assumed no module registers limits. | [boilerplate#20](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/20) | Production defaults and system roles; core tests pass inside this product. Product-specific fixtures (plans, custom roles with permissions) stay in `Monitoring/Shared/Tests/Support`, which is where they belong. |

## Found while building the frontend

A Next.js frontend talks to the API through its own server (a
backend-for-frontend). Building it showed three more gaps:

| Gap | Problem | Fixed upstream | What the product uses now |
|-----|---------|----------------|---------------------------|
| 🟠 Proxies | Requests through a proxy all came from its address: rate limits, IP allow-lists, sign-ins and audit logs saw the frontend server. | [boilerplate#21](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/21) | `TRUSTED_PROXIES` set to the frontend server. |
| 🟠 Profile | A user could not change their name or e-mail address. | [boilerplate#22](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/22) | `PUT /api/v1/auth/profile` |
| 🟠 Language | Every message, validation error and e-mail was in English. | [boilerplate#23](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/23) | Answers follow `Accept-Language`; the modules ship their Turkish texts in `lang/tr.json` (loaded with `loadJsonTranslationsFrom()`), and alerts follow each recipient's language. |

One gap was the product's own: listing monitors gave no availability, so the
frontend fetched it once per row. `GET /monitors?include=uptime` now adds 30
days per monitor, computed for the whole page with one query.

## Found in a billing review

Preparing Kule for paid customers, a review of the Stripe integration found
four problems in the boilerplate's Subscription module. All four were fixed
upstream in [boilerplate#26](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/26), and the product takes them as they are:

| Gap | Problem | What the product uses now |
|-----|---------|---------------------------|
| 🔴 Plan changes | Moving between paid plans (monthly to yearly) opened a second checkout and canceled the old subscription at once: the unused part was lost. Cashier 16 could not swap prices at all, since `subscription_items` lacked its meter columns. | The price changes in place, prorated by Stripe. |
| 🔴 Downgrades | Moving to the free plan canceled the paid subscription at once, and an organization whose paid subscription ended had no plan. | The paid plan runs to the end of its period; then the free plan takes over, and the downgrade listeners pause what no longer fits. |
| 🟠 Customer portal | Customers could not update their card or download invoices. | `POST /api/v1/subscriptions/portal`, behind the "Manage billing" button. |
| 🟠 Webhook signatures | Unsigned Stripe webhooks were accepted when `STRIPE_WEBHOOK_SECRET` was empty. | Production refuses them until it is set. |

The free-plan fallback uses `AssignFreePlan`, which the product had already
built (for organizations created before the plans were seeded). It now lives
upstream too.

## Found in the first test checkout

The first Stripe test-mode checkout of Pro charged at once, although the plan
has a 14-day trial:

| Gap | Problem | What the product uses now |
|-----|---------|---------------------------|
| 🟡 Trials | `POST /api/v1/subscriptions` granted the plan's trial only when the request sent `use_trial`, and the README did not mention it. The frontend left it out. | Fixed upstream in [boilerplate#27](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/27): the trial applies unless `use_trial: false`. The frontend also sends `use_trial: true`. |

## Found in a failed payment

A Pro customer's renewal payment failed. Within a day, the organization had the
free limits: monitors above 3 were paused, and the daily pruning deleted every
check older than 7 days, although the payment went through on a retry.

| Gap | Problem | What the product uses now |
|-----|---------|---------------------------|
| 🔴 Failed payments | `activeSubscription()` accepted only active and trialing subscriptions, with Stripe and with Paddle. A past due subscription, which the provider is still retrying, counted as no subscription: the free limits applied at the first failed payment, and `OrganizationSubscriptionChanged` let modules act on them at once. | Fixed upstream in [boilerplate#43](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/43): a payment grace period (`BILLING_PAST_DUE_GRACE_DAYS`, 7 days) keeps the plan, and `subscriptions:end-payment-grace` reports its end. |

Losing data is worse than losing limits, so the product goes further than the
grace period: `monitors:prune-checks` keeps the retention of the plan being
paid for as long as the subscription is past due
(`MonitoringLimits::checkRetentionDaysToKeep()`). History is only deleted down
to the free plan's 7 days once the subscription has ended.

### Plan downgrades

On `OrganizationSubscriptionChanged`, the product brings existing resources in
line with the plan now in effect. Nothing is deleted:
- Monitors that no longer fit are paused, newest first, and audited as `monitor.paused_by_plan`. This covers monitors above the limit and heartbeat monitors without the feature.
- Intervals below the plan's minimum are raised to it.
- Public status pages above the limit are unpublished, newest first.

Paused monitors and private pages stay that way until the plan allows them.
Resuming or publishing them answers `402` until then, and an upgrade does not
resume anything on its own. The listeners are idempotent, as the event
requires.

## Found in a plan switch

A Pro customer on the monthly plan clicked "Switch to Pro" on the yearly plan.
The card on file was charged at once and the plan changed, with no
confirmation and no amount shown.

| Gap | Problem | What the product uses now |
|-----|---------|---------------------------|
| 🟠 Plan change charges | Moving a paid subscription to another paid plan swaps it in place, and the provider charges the prorated difference to the payment method on file with no checkout page. The API had no way to tell a client what the change would charge, so it could not warn the user. | Fixed upstream in [boilerplate#47](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/47): `POST /api/v1/subscriptions/preview` and `BillingGateway::previewSwap()`. The plans page asks before every paid plan change and shows the amount charged now. |

## Summary

| Area | Verdict |
|------|---------|
| Structure, slices, routing | ✅ Works; module registration documented |
| Tenancy and isolation | ✅ Works; helpers for other tenants and system records |
| Plans and limits | ✅ Counters, module defaults, plan catalogue extension, downgrade event |
| Roles and permissions | ✅ Enforced with `tenant.permission` |
| Webhooks | ✅ Works; event catalogue endpoint |
| Audit | ✅ Works for requests and background events |
| GDPR | ✅ Export contributors, erasure observable |
| Settings and feature flags | ✅ Configurable flag list |
| Security | ✅ Configurable `security.check`, shared SSRF guard and IP allow-list helpers, trusted proxies |
| Accounts | ✅ Profile changes with re-verification of a new e-mail address |
| Localization | ✅ Answers, validation and e-mails in the client's or user's language; modules add their own translations |

No gap remains open. The product's glue code is down to what is genuinely its
own: its plan catalogue (`monitoring.defaults`, `monitoring.plans`), its
permissions and the reconciliation after a downgrade.
