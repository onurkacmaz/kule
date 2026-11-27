# Web Push / PWA Alerts Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A user installs the Kule web app on their phone (PWA), turns on push, and receives outage, recovery and escalation alerts as native notifications, with an Acknowledge action on the notification.

**Architecture:** A new channel type `push` plugs into the existing alert pipeline: `NotificationChannelType::PUSH` + `PushDriver` (implements `ChannelDriver`) sends Web Push (VAPID) to every stored subscription of the channel's target users. Subscriptions live in a new table owned by the user. The frontend gets a manifest, a service worker and a settings toggle. Acknowledge uses the existing signed acknowledgement link (`AcknowledgementLink`).

**Tech Stack:** Laravel 12, `minishlink/web-push`, Next.js 16 (read `kule-fe/node_modules/next/dist/docs/` first: this Next version differs from older ones), service worker written by hand (no extra PWA plugin).

**Spec:** `docs/superpowers/specs/2026-11-27-feature-roadmap-design.md` (item 4)

## Global Constraints

- Available on all plans (not in `isAdvanced()`).
- VAPID keys come from env `WEBPUSH_VAPID_PUBLIC_KEY`, `WEBPUSH_VAPID_PRIVATE_KEY`, `WEBPUSH_SUBJECT`; `php artisan webpush:keys` generates a pair. Push is hidden in the UI and refused by the API when keys are missing.
- Subscription endpoints and keys are credentials: stored encrypted, never returned in full.
- A gone subscription (HTTP 404 or 410 from the push service) is deleted on the spot.
- iOS only supports push for installed PWAs (16.4+): the UI must say so when not installed.
- Notification text is short: title `{monitor name} is down`, body cause, localized with the user's locale.
- Content is visible by default: nothing in the UI waits on the service worker to render.

## Review Focus

- A user with two devices: both are notified once each, and acknowledging on one stops escalation for both.
- Revoked permission in the browser: next send fails with 410, subscription removed, channel stays valid.
- Quiet hours (`quiet_hours` on channels): only critical alerts pass, same as other channels (reuse, do not reimplement).
- A removed team member: their subscriptions stop receiving alerts for that organization.
- Payload over 4 KB: Web Push rejects it, so the driver truncates the body to stay under 3 KB.

---

### Task 1: Subscriptions table and API

**Files:**
- Create: `src/Features/Monitoring/Infrastructure/Eloquent/Migrations/2026_11_27_000003_create_push_subscriptions_table.php`, `.../Models/PushSubscription.php`
- Create slices: `src/Features/Monitoring/CreatePushSubscription/`, `DeletePushSubscription/` (mirror `CreateNotificationChannel` layout)
- Test: `.../CreatePushSubscription/Tests/Feature/CreatePushSubscriptionTest.php`

**Interfaces:**
- Produces: table `push_subscriptions(id uuid, user_id, organization_id, endpoint text encrypted, p256dh text encrypted, auth text encrypted, user_agent string nullable, last_used_at, created_at)`; `POST api/v1/push-subscriptions` body `{endpoint, keys:{p256dh,auth}}` (idempotent on endpoint hash); `DELETE api/v1/push-subscriptions/{id}`; `GET api/v1/push/config` returns `{ "enabled": bool, "public_key": ?string }`.

- [ ] **Step 1: Write failing tests**: `test_stores_subscription_for_current_user`, `test_same_endpoint_is_not_duplicated`, `test_cannot_delete_another_users_subscription`, `test_config_reports_disabled_without_keys`.
- [ ] **Step 2: Run** `php artisan test --filter=CreatePushSubscriptionTest` Expected: FAIL.
- [ ] **Step 3: Implement** with `composer require minishlink/web-push` and an endpoint-hash unique index.
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: store web push subscriptions`

### Task 2: Push channel type and driver

**Files:**
- Modify: `Shared/Enums/NotificationChannelType.php` (add `PUSH`, `secretKeys()` returns `[]`), `Shared/Alerting/ChannelDrivers.php`, `Shared/Support/NotificationChannelRules.php`
- Create: `Shared/Alerting/Drivers/PushDriver.php`, `src/Features/Monitoring/Config/` keys for webpush, `.../Commands/GenerateWebPushKeys.php`
- Test: `Shared/Tests/Feature/PushDriverTest.php` (style of `ChannelDriversTest`)

**Interfaces:**
- Consumes: `ChannelDriver::send(NotificationChannel $channel, AlertMessage $message): void`, `ChannelDeliveryFailed`.
- Produces: channel `config` shape `{ "user_ids": [uuid,...] }` (empty means every admin and owner); `PushDriver` fans out to those users' subscriptions, passes `url` and an `acknowledge_url` in the payload data, throws `ChannelDeliveryFailed` only when every subscription failed.

- [ ] **Step 1: Write failing tests** with `WebPush` faked through a binding: sends to all devices, 410 deletes the subscription, all-fail throws `ChannelDeliveryFailed`, payload under 3 KB, quiet hours respected.
- [ ] **Step 2: Run** `php artisan test --filter=PushDriverTest` Expected: FAIL.
- [ ] **Step 3: Implement** driver and enum wiring; validation rule: every `user_ids` entry belongs to the organization.
- [ ] **Step 4: Run** `php artisan test --filter=PushDriverTest` and `--filter=ChannelDriversTest`. Expected: PASS.
- [ ] **Step 5: Commit** `feat: add push notification channel`

### Task 3: Frontend PWA shell

**Files:**
- Create: `kule-fe/src/app/manifest.ts` (Next metadata route), `kule-fe/public/sw.js`, app icons under `kule-fe/public/` (use the existing brand mark; do not invent a new logo)
- Test: vitest for the service worker's `push` and `notificationclick` handlers (extract pure functions to `kule-fe/src/lib/push/`)

**Interfaces:**
- Produces: manifest (`display: standalone`, `start_url: /dashboard`, theme colours from the existing palette); `sw.js` handles `push` (show notification from JSON payload) and `notificationclick` (open `url`, or `POST` the acknowledge link when the action `ack` is chosen).

- [ ] **Step 1: Write failing tests** for payload parsing and click routing.
- [ ] **Step 2: Run** `npm run test`. Expected: FAIL.
- [ ] **Step 3: Implement** manifest and worker; the worker must not cache API responses (alerts are live data).
- [ ] **Step 4: Run** tests and `npm run typecheck`. Expected: PASS.
- [ ] **Step 5: Commit** `feat: add PWA manifest and push service worker`

### Task 4: Settings toggle and channel form

**Files:**
- Modify: notification settings under `kule-fe/src/app/(app)/settings/`, channel form for the new `push` type, `kule-fe/messages/*.json`
- Create: `kule-fe/src/lib/push/subscribe.ts`
- Test: vitest for `subscribe.ts` (mock `navigator.serviceWorker` and `PushManager`)

**Interfaces:**
- Consumes: `GET /push/config`, `POST /push-subscriptions`. Produces: `subscribeToPush(): Promise<'subscribed'|'denied'|'unsupported'|'needs-install'>`.

- [ ] **Step 1: Write failing tests** for each return value.
- [ ] **Step 2: Run** `npm run test`. Expected: FAIL.
- [ ] **Step 3: Implement** the toggle ("Alerts on this device"), an inline iOS "Add to Home Screen first" note, and a "Send test" action that calls the existing channel test endpoint.
- [ ] **Step 4: Run** tests and typecheck. Expected: PASS.
- [ ] **Step 5: Commit** `feat: let users enable push alerts on their device` and add `CHANGELOG.md` + `docs/UPTIME.md` entries.

## Self-review notes

`PushDriver`, `PushSubscription`, `subscribeToPush` names are consistent. Env keys are stated once (Global Constraints).
