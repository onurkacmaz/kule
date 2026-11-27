# SMTP, UDP and gRPC Checks Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Three new monitor types, `smtp`, `udp` and `grpc`, checked like the existing `tcp` and `dns` types.

**Architecture:** Add enum cases to `MonitorType`, validation branches to `MonitorRules::rules`, and probe methods to `NetworkProbe` (SMTP, UDP) and a new `GrpcProbe` (gRPC standard health protocol over HTTP/2). `MonitorProbe::probe` gets three `match` arms. Results are `CheckResult`, so incidents, alerts, status pages and SLA work unchanged. No schema change beyond two nullable columns.

**Tech Stack:** Laravel 12, PHP sockets (`stream_socket_client`), `curl` with HTTP/2 for gRPC (no gRPC PHP extension required).

**Spec:** `docs/superpowers/specs/2026-11-27-feature-roadmap-design.md` (item 3)

## Global Constraints

- All hosts pass `MonitorRules::host(publicOnly: true)` and are resolved through `NetworkProbe::publicAddress` before connecting (SSRF: no private ranges, same as TCP).
- Types are available on every plan (no feature flag). They count toward the existing `monitors` limit.
- Timeouts honour `monitors.timeout_seconds` (1 to 30).
- SMTP never sends mail and never authenticates: it reads the banner, sends `EHLO kule.watch`, then `QUIT`.
- gRPC uses the standard `grpc.health.v1.Health/Check` service only.

## Review Focus

- UDP has no handshake: "no reply" is only a failure when `udp_expect` is set; otherwise a send that raises no ICMP error is UP. Document this in the API response description.
- SMTP server that answers `421` or `554` banner: DOWN with the banner text in `error`, truncated by `CheckResult::down`.
- SMTP with implicit TLS (port 465) vs STARTTLS (587/25): `smtp_security` enum `none|starttls|tls`.
- gRPC `NOT_SERVING` and `SERVICE_UNKNOWN` map to DOWN with the status name; connection reset mid-frame is DOWN, not an exception.
- A host resolving to both public and private addresses: refused.

---

### Task 1: Enum, migration, validation

**Files:**
- Modify: `src/Features/Monitoring/Shared/Enums/MonitorType.php`, `src/Features/Monitoring/Shared/Support/MonitorRules.php`, `src/Features/Monitoring/Infrastructure/Eloquent/Models/Monitor.php` (fillable/casts)
- Create: `src/Features/Monitoring/Infrastructure/Eloquent/Migrations/2026_11_27_000002_add_smtp_udp_grpc_options_to_monitors_table.php`
- Test: `src/Features/Monitoring/CreateMonitor/Tests/Feature/` new `CreateNetworkMonitorTypesTest.php`

**Interfaces:**
- Produces: `MonitorType::SMTP = 'smtp'`, `UDP = 'udp'`, `GRPC = 'grpc'`; columns `smtp_security` (string nullable, default `starttls`), `udp_payload` (string nullable, hex), `udp_expect` (string nullable, hex), `grpc_service` (string nullable); rules: smtp requires `host`, `port` (default 25), `smtp_security`; udp requires `host`, `port`, optional hex `udp_payload`/`udp_expect` max 512 hex chars; grpc requires `host`, `port`, optional `grpc_service`, `grpc_tls` boolean.

- [ ] **Step 1: Write failing tests**: `test_creates_smtp_monitor`, `test_udp_payload_must_be_hex`, `test_private_host_is_rejected_for_each_type`, `test_grpc_service_is_optional`.
- [ ] **Step 2: Run** `php artisan test --filter=CreateNetworkMonitorTypesTest` Expected: FAIL.
- [ ] **Step 3: Implement** enum cases, rules branches (copy the TCP branch), migration with `down()`.
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: add smtp, udp and grpc monitor types`

### Task 2: SMTP and UDP probes

**Files:**
- Modify: `src/Features/Monitoring/Shared/Support/NetworkProbe.php`, `src/Features/Monitoring/Shared/Support/MonitorProbe.php`
- Test: `src/Features/Monitoring/Shared/Tests/Feature/NetworkProbeSmtpUdpTest.php`

**Interfaces:**
- Produces: `NetworkProbe::smtp(string $host, int $port, string $security, int $timeout): CheckResult`; `NetworkProbe::udp(string $host, int $port, ?string $payloadHex, ?string $expectHex, int $timeout): CheckResult`. `MonitorProbe::probe` routes `SMTP` and `UDP` to them.

- [ ] **Step 1: Write failing tests** against a local fake server opened with `stream_socket_server` (tests may use loopback by faking `publicAddress`; subclass `NetworkProbe` as the existing `MonitorProbeTest` does): `220 ok` banner is UP and response time set; `554` banner DOWN; no listener DOWN; UDP echo server with matching `udp_expect` UP; UDP wrong reply DOWN; UDP without expect UP.
- [ ] **Step 2: Run** the class. Expected: FAIL.
- [ ] **Step 3: Implement.** SMTP: connect (wrap in TLS for `tls`), read the banner line, send `EHLO kule.watch`, if `starttls` and advertised do `STARTTLS` and verify the certificate handshake succeeds, send `QUIT`. UDP: `stream_socket_client("udp://...")`, write payload (empty payload sends one zero byte), read with timeout.
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: probe smtp and udp services`

### Task 3: gRPC health probe

**Files:**
- Create: `src/Features/Monitoring/Shared/Support/GrpcProbe.php`
- Modify: `src/Features/Monitoring/Shared/Support/MonitorProbe.php`
- Test: `src/Features/Monitoring/Shared/Tests/Feature/GrpcProbeTest.php`

**Interfaces:**
- Produces: `GrpcProbe::check(string $host, int $port, bool $tls, ?string $service, int $timeout): CheckResult`. Sends a unary request to `/grpc.health.v1.Health/Check` with body `00 00000000` + protobuf of `HealthCheckRequest{service}` (hand-encoded: field 1, string), `content-type: application/grpc`, `te: trailers`; parses the 5-byte frame header and reads the status field (1 = SERVING).
- Consumes: `NetworkProbe::publicAddress` for the SSRF check (make it `public` or extract to a shared `PublicAddress` helper in this task).

- [ ] **Step 1: Write failing tests** with a stubbed transport (inject a callable that returns raw response bytes and trailers): SERVING is UP; NOT_SERVING DOWN; trailer `grpc-status: 12` DOWN with "UNIMPLEMENTED"; truncated frame DOWN.
- [ ] **Step 2: Run** the class. Expected: FAIL.
- [ ] **Step 3: Implement** with `curl_setopt(CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_2_PRIOR_KNOWLEDGE)` for plaintext and ALPN for TLS; collect trailers via `CURLOPT_HEADERFUNCTION`.
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: probe grpc health service`

### Task 4: Availability flag, API resource and frontend form

**Files:**
- Modify: `src/Features/Monitoring/Shared/Resources/MonitorResource.php`, `src/Features/Monitoring/GetMonitoringUsage/` (expose which types are available), monitor form under `kule-fe/src/app/(app)/monitors/`, `kule-fe/messages/*.json`, `docs/UPTIME.md`, `CHANGELOG.md`
- Test: resource assertions in the Task 1 test class; vitest for the form fields

**Interfaces:**
- Consumes: new columns of Task 1. Produces: fields in `MonitorResource`; type picker entries with per-type fields (security select for SMTP, hex inputs for UDP, service and TLS toggle for gRPC).

- [ ] **Step 1: Write failing tests** for resource output and for the form showing only the fields of the selected type.
- [ ] **Step 2: Run** backend filter and `npm run test`. Expected: FAIL.
- [ ] **Step 3: Implement**, add `CHANGELOG.md` and `docs/UPTIME.md` entries.
- [ ] **Step 4: Run** both suites plus `npm run typecheck`. Expected: PASS.
- [ ] **Step 5: Commit** `feat: show smtp, udp and grpc monitors in the app`

## Self-review notes

Signatures consistent: `NetworkProbe::smtp/udp`, `GrpcProbe::check`, enum cases. Task 3 depends on `publicAddress` visibility and states how it is handled.
