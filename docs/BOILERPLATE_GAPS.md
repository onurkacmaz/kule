# Measuring the boilerplate

This product was built to answer one question: **can a real application be
built on laravel-saas-boilerplate without changing its core?**

**Answer: yes.** The Monitoring and StatusPage modules (20 vertical slices) use
every boilerplate module (Auth, Tenant, Acl, Subscription, Webhooks, Audit,
Compliance) and its infrastructure (tenancy, rate limiting, security
middleware, cache, HTTP helpers, Scramble). The only boilerplate files touched
are registration points:

| File | Change |
|------|--------|
| `bootstrap/providers.php` | Registers `MonitoringServiceProvider` and `StatusPageServiceProvider` |
| `database/seeders/DatabaseSeeder.php` | Calls `MonitoringSeeder` |

The full suite (the boilerplate's 387 tests plus 154 for the product) passes on
SQLite and PostgreSQL, above the CI coverage gate of 90%.

It was not free, though. In 9 places the product had to work around the core
(🔴 / 🟠 below). Each one became a small, backward compatible improvement
upstream ([boilerplate#11](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/11) to [boilerplate#16](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/16)), and the product now uses them instead of
its workarounds. Each gap below ends with its **status**.

Legend: 🔴 the feature looks available but does not work for applications ·
🟠 an extension point is missing, so a workaround was needed · 🟡 friction or
documentation.

## What worked out of the box

- **Vertical slices.** A module is a service provider plus slices. `LoadsApiRoutes` puts every route in the `api` group, so audit, security headers and Scramble cover the new endpoints with no extra work.
- **Tenancy.** `BelongsToOrganizationTrait` scopes queries and fills `organization_id`. The `forOrganization()` and `withoutOrganization()` macros cover jobs and public endpoints, and the `tenant.*` middleware compose well.
- **Plans.** `limits` and `features` are free-form JSON. `ResourceLimits::getLimit($key, $default)` allows module-level defaults.
- **Metering.** `UsageTracker::track()` records any resource.
- **Webhooks.** `WebhookDispatcher::dispatch()` accepts any event name. Wildcard subscriptions (`monitor.*`), signing, retries and delivery logs worked for the new events unchanged.
- **SSRF protection.** `WebhookUrlGuard` and the `SafeWebhookUrl` rule were reused to validate monitor URLs and to re-check them before each request.
- **Settings.** Timezone, date and time formats and `notification_preferences.email` were used as they are.
- **ACL.** Custom roles, system permissions (`organization_id = NULL`), attaching permissions and invitations with a custom role all worked through the API.
- **Onboarding.** New organizations are subscribed to the free plan automatically.
- **Helpers.** `ApiError`, `Pagination`, `CacheService`, the JSON 404 handling and Scramble's tenant header all worked as they are.

## Gaps

### 🔴 1. Permissions are never enforced

Permissions can be created, attached to roles and assigned, but nothing checks
them. There is no middleware, gate or helper. Only `tenant.role:<slug>`
exists, so a custom role's permissions have no effect.

There are also two independent ways to give a user a role:
- `organization_user.role_id`, the membership role,
- `user_roles` (`POST /users/{user}/roles`), which has no organization column.

Which one should grant access is undefined.

- **Workaround.** `MonitoringPermissions::allows()` and a `tenant.permission:<slug>` middleware. Owners and admins always pass. Otherwise the user needs the permission through the membership role or through a `user_roles` role of the same organization. Deleted roles and permissions are ignored.
- **Suggested fix.** Move this into `Infrastructure/Tenant`: `Organization::userHasPermission()`, a `tenant.permission` alias, and documentation of which assignment counts.
- **Status: fixed** in [boilerplate#11](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/11), exactly as suggested. A `user_roles` role only counts while the user is still a member. The product's routes use the core `tenant.permission`, its alert recipients `Organization::userHasPermission()`; `MonitoringPermissions` only defines and seeds the permissions.

### 🔴 2. `limit:<resource>` only works for `users` and `api_calls`

`UsageTracker::getCurrentCount()` returns `0` for every other resource. As a
result, `limit:monitors` (or the seeded `projects` limit) never blocks, and
`GET /api/v1/usage` reports 0 for them.

- **Workaround.** A `ResourceCounters` registry, where each module registers a counter, and a `quota:<resource>` middleware with the same 429 response shape.
- **Suggested fix.** Add `UsageTracker::registerCounter(string $resource, Closure $counter)` and use it in `getCurrentCount()`.
- **Status: fixed** in [boilerplate#12](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/12). The product registers its `monitors` and `status_pages` counters there, so `GET /api/v1/usage` reports them, and `ResourceCounters` is gone. `quota:<resource>` stays, as a thin middleware: `limit:<resource>` treats a plan without the limit as unlimited, while the product falls back to `monitoring.defaults` (see the smaller points).

### 🟠 3. No route guard for plan features

`ResourceLimits::hasFeature()` exists, but there is no `feature:<name>` middleware.

- **Workaround.** Handlers check the feature and answer `402` with `upgrade_required`.
- **Suggested fix.** Add a `plan.feature:<name>` middleware.
- **Status: fixed** in [boilerplate#13](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/13). The product cannot use it yet: its paid features depend on the request body (`type=heartbeat`, `branding`), not on the route, so the handlers keep checking them.

### 🟠 4. Organization feature flags are a closed list

`UpdateOrganizationSettingsRequest` only accepts `advanced_analytics`,
`api_access` and `custom_branding`, so an application cannot add its own flags.

- **Workaround.** The product reuses the existing flags (`advanced_analytics` unlocks percentiles, `custom_branding` shows status page branding).
- **Suggested fix.** Read the allowed flags from `config('settings.feature_flags')`.
- **Status: fixed** in [boilerplate#13](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/13). The product keeps the existing flags, which fit; a new flag is now one config entry.

### 🟠 5. The GDPR export cannot be extended

`UserDataExporter` is `final` and has no hook, so application data cannot join
the export.

- **Workaround.** `GdprExportHandler` and `GdprDownloadHandler` are rebound in the container to subclasses that append a `monitoring` section. This works, but it breaks if the handlers change.
- **Suggested fix.** An exporter contributor registry (or an event) that `UserDataExporter` collects from.
- **Status: fixed** in [boilerplate#14](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/14). `MonitoringDataExporter` implements `ExportsUserData` and is tagged `UserDataExporter::CONTRIBUTORS`; the two handler subclasses are gone.

### 🟠 6. Deleting an organization is not observable from GDPR erasure

`OrganizationDeleted` is only dispatched by `DELETE /organizations/{id}`.
`GdprDeleteHandler` deletes organizations without it. Soft deletes do not
cascade, so the monitors of an erased organization would keep running.

- **Workaround.** Listen to the Eloquent `eloquent.deleted: App\Models\Organization` event.
- **Suggested fix.** Dispatch `OrganizationDeleted` from `GdprDeleteHandler` too.
- **Status: fixed** in [boilerplate#14](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/14). Both modules listen to `OrganizationDeleted` instead of the Eloquent event.

### 🟠 7. `AuditLogger` cannot log for an organization outside a request

The organization comes from `TenantContext` (or the request), which is empty
in queued jobs and public endpoints.

- **Workaround.** Set `TenantContext` temporarily around `AuditLogger::action()`.
- **Suggested fix.** An optional `organizationId` argument.
- **Status: fixed** in [boilerplate#15](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/15). `AuditMonitoringEvents` passes the monitor's organization and no longer touches `TenantContext`.

### 🟠 8. `CacheService` cannot forget custom keys

`generateKey()` is private and only fixed `clear*()` methods exist, so a value
cached with `remember()` cannot be invalidated.

- **Workaround.** Public status pages are cached for 30 seconds instead of being invalidated on change.
- **Suggested fix.** `CacheService::forget(string $key)`.
- **Status: fixed** in [boilerplate#15](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/15). `StatusPageCache` forgets a page when it is edited or one of its monitors changes status, name or pause state, so outages show at once. The cache lifetime now only bounds how old the uptime figures get.

### 🟠 9. `security.check` is not configurable

Its thresholds are hard-coded: more than 100 requests per minute per IP is
"suspicious", and 5 violations block the IP for 24 hours. A job server
sending heartbeats would be locked out for a day.

- **Workaround.** The heartbeat endpoint uses only `throttle`. The public status page puts a stricter `throttle` (60/min) in front of `security.check`.
- **Suggested fix.** Move the thresholds and block duration to config.
- **Status: fixed** in [boilerplate#16](https://github.com/onurkacmaz/laravel-saas-boilerplate/pull/16) (`config/security.php`, `security.check:<requests per minute>`). The product keeps its routes as they are: even with `security.check:0`, a heartbeat whose body looks suspicious would count towards a one-day IP block.

### 🟡 10. Smaller points

- **`ip.whitelist`.** It only takes static route parameters. The per-monitor allow-list reimplements the same `IpUtils::checkIp()` matching.
- **Registration.** Route UUID patterns live in `AppServiceProvider`, middleware aliases in `bootstrap/app.php` and schedules in `routes/console.php`. A module can register all three from its provider (`Route::patterns()`, `Router::aliasMiddleware()`, `callAfterResolving(Schedule::class)`), but the boilerplate does not document it.
- **Webhook event catalogue.** `config('webhooks.events')` is informational only. Nothing reads it, and there is no endpoint listing the events. The product appends its events to it for consistency.
- **SSRF config name.** The `webhooks.allow_private_urls` setting also governs the URL guard reused for monitors. A neutral name, with the guard moved to `Infrastructure/Security`, would fit better.
- **Seeding.** `PlanSeeder` cannot be extended. `MonitoringSeeder` merges limits and features into plans by slug, and `DatabaseSeeder` needs one line per module.
- **Tests.**
  - `OrganizationSettingFactory` randomizes `notification_preferences` and `feature_flags`, which made tests flaky until they pinned those values.
  - `userInOrganization()` (in `tests/Pest.php`) creates organization-scoped "owner"/"admin" roles instead of using the system roles.
  - The product keeps its own fixtures in `Monitoring/Shared/Tests/Support`.
- **Scramble.** It resolves `FormRequest::rules()` without a tenant. A rule that queries the database must cope with a missing tenant, or it aborts the test transaction on PostgreSQL. Worth a note in CONTRIBUTING.
- **Plan downgrades.** Nothing reconciles resources above a new, lower limit (extra monitors, intervals below the new minimum). The product does not handle it either.
- **Default limits.** `ResourceLimits` only has hard-coded defaults for organizations without a subscription. A plan without a limit is unlimited, and a module cannot supply its own default, which is why `quota:<resource>` remains.
- **System records.** Creating a system permission (`organization_id = NULL`) while a tenant is set stamps the tenant on it, so `MonitoringPermissions::ensureAll()` clears `TenantContext` around it.

## Summary

| Area | Verdict |
|------|---------|
| Structure, slices, routing | ✅ Works |
| Tenancy and isolation | ✅ Works |
| Plans and limits | ✅ Counters for custom resources; ⚠️ no per-module default limits |
| Roles and permissions | ✅ Enforced with `tenant.permission` |
| Webhooks | ✅ Works |
| Audit | ✅ Works for requests and background events |
| GDPR | ✅ Export contributors, erasure observable |
| Settings and feature flags | ✅ Configurable flag list |
| Security middleware | ✅ Configurable |

With the upstream fixes, the product dropped its permission checks, resource
counter registry, GDPR handler overrides, tenant juggling around audit logs and
its status page cache workaround. What remains is listed in the smaller points.
