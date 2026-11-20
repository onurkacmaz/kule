# Hetzner VPS Migration Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Run `kule` (API) and `kule-fe` (frontend) with Postgres 18 and Valkey on one Hetzner VPS instead of Laravel Cloud, with automatic TLS for customer custom domains, push-to-deploy and tested backups.

**Architecture:** Docker Compose on the VPS: `caddy`, `app` (php-fpm), `queue`, `scheduler`, `web` (Next.js standalone), `postgres:18`, `valkey`. Images are built in GitHub Actions, pushed to GHCR, and pulled on the VPS over SSH. Caddy terminates TLS, using on-demand TLS for custom domains gated by an API `ask` endpoint.

**Tech Stack:** Laravel 12 / PHP 8.4, Next.js 16, Postgres 18, Valkey, Caddy 2, Docker Compose, GitHub Actions + GHCR, rclone.

**Spec:** `docs/superpowers/specs/2026-11-20-hetzner-migration-design.md` (in repo `kule`)

## Global Constraints

- Server: 2 vCPU, 4 GB RAM, Ubuntu LTS, empty. Never build images on the VPS.
- Postgres 18 and Valkey are reachable only on the internal Docker network. Public ports: 22, 80, 443 only.
- Memory limits start at: postgres ~1 GB, app + queue ~1 GB, web ~512 MB, valkey ~256 MB. 2 GB swap.
- Backups: nightly `pg_dump` custom format, copied off-server with rclone, 14 days kept; weekly Hetzner snapshot.
- Real `.env` files are never committed. Only `.env.prod.example`.
- Mail, object storage, Paddle/Stripe, Sentry/Nightwatch stay unchanged.
- `kule-fe/AGENTS.md`: this Next.js has breaking changes; read `node_modules/next/dist/docs/` before changing `next.config.ts`.
- Commit messages in English. Laravel Cloud stays running until the VPS is verified (rollback).
- Existing code style: `kule` uses vertical feature slices under `src/Features/<Module>/<Feature>/`, Pint for style, tests in each feature's `Tests/`.

## Review Focus

- `ask` endpoint called for an unknown, `failed`, `suspended` or `pending` domain: must answer 404, never 200 (otherwise anyone can make Caddy request certificates).
- `ask` endpoint with a missing or wrong token: 403. Host given with uppercase, port or trailing dot: normalised before lookup.
- CNAME check where DNS returns uppercase or a trailing dot: still counts as ready; no CNAME at all: not ready, not an exception.
- Deploy where `migrate --force` fails: the running containers must not be switched to the new image.
- Backup script where `pg_dump` or the upload fails: non-zero exit, and old backups must not be pruned.
- Queue worker during deploy: must finish the current job (`queue:restart` / graceful stop), no lost jobs.
- Valkey unavailable at scheduler start: container should restart, not silently skip `onOneServer` commands.

---

### Task 1: Custom domain provisioner for Caddy (API)

**Files:**
- Create: `src/Features/StatusPage/Shared/Support/CustomDomains/CaddyProvisioner.php`
- Modify: `src/Features/StatusPage/Shared/Support/CustomDomains/DnsResolver.php` (add `cname`)
- Modify: `src/Features/StatusPage/StatusPageServiceProvider.php:86-95` (add `'caddy'` case)
- Modify: `src/Features/StatusPage/Config/status_pages.php` (nothing new needed except docs comment; reuse `cname_target`)
- Modify: `.env.example` (document `STATUS_PAGE_DOMAIN_PROVISIONER=caddy`)
- Test: `src/Features/StatusPage/Shared/Tests/Unit/CaddyProvisionerTest.php`

**Interfaces:**
- Consumes: `CustomDomainProvisioner` (`create(string): ProvisionedDomain`, `find(string): ?ProvisionedDomain`, `delete(string): void`), `ProvisionedDomain(id, ready, failed, records)`, `DnsResolver`.
- Produces: `DnsResolver::cname(string $host): list<string>` (lowercased, no trailing dot); `CaddyProvisioner::__construct(DnsResolver $dns, string $cnameTarget)`; provisioner key `caddy`.

Semantics: `id` is the domain itself. `ready` is true when the domain's CNAME equals `cname_target`. Never `failed` (the manager's timeout handles that). `delete` is a no-op (Caddy has no per-domain state). Old Laravel Cloud provider ids are harmless: `find` treats any id as a domain name.

- [ ] **Step 1: Write failing tests** in `CaddyProvisionerTest`: `test_ready_when_cname_points_to_target` (resolver fake returns `['Domains.Kule.Watch.']`, target `domains.kule.watch`, expect `ready === true`), `test_not_ready_without_cname` (empty array, `ready === false`, no exception), `test_not_ready_when_cname_points_elsewhere`, `test_delete_is_noop`, `test_id_is_the_domain`.
- [ ] **Step 2: Run** `php artisan test --filter=CaddyProvisionerTest`. Expected: FAIL (class not found).
- [ ] **Step 3: Implement** `DnsResolver::cname` with `dns_get_record($host, DNS_CNAME)` (suppress warnings like `txt` does, normalise with `strtolower` and `rtrim('.')`), and `CaddyProvisioner` per the semantics above.
- [ ] **Step 4: Register** `'caddy' => new CaddyProvisioner(app(DnsResolver::class), (string) $config['cname_target'])` in the provider's `match`.
- [ ] **Step 5: Run** the test again and `./vendor/bin/pint --test`. Expected: PASS, no style diffs.
- [ ] **Step 6: Commit** `feat: add Caddy custom domain provisioner`.

### Task 2: TLS `ask` endpoint (API)

**Files:**
- Create: `src/Features/StatusPage/TlsAllowed/Application/TlsAllowedController.php`, `.../TlsAllowed/Routes/web.php` (follow how another feature registers routes and its service provider; scaffold with `php artisan make:feature StatusPage:TlsAllowed` if it fits)
- Modify: `src/Features/StatusPage/Config/status_pages.php` (add `custom_domains.tls_ask_token` from env `TLS_ASK_TOKEN`)
- Modify: `.env.example`
- Test: `src/Features/StatusPage/TlsAllowed/Tests/Feature/TlsAllowedTest.php`

**Interfaces:**
- Consumes: `StatusPage` model columns `custom_domain`, `custom_domain_status` (`CustomDomainStatus::PROVISIONING` / `ACTIVE`).
- Produces: `GET /internal/tls-allowed?domain=<host>&token=<secret>`: 200 when allowed, 404 when not, 403 on bad token. Caddy `ask` URL in Task 5 uses exactly this.

Allowed = `domain` (lowercased, port and trailing dot stripped) equals a `StatusPage.custom_domain` whose status is `provisioning` or `active`. Apps own hosts (the `APP_HOSTS`-style names) are given static site blocks in Caddy and do not go through `ask`. Compare the token with `hash_equals`. Throttle lightly.

- [ ] **Step 1: Write failing tests**: `test_active_domain_allowed` (200), `test_provisioning_domain_allowed` (200), `test_pending_failed_suspended_unknown_domain_denied` (404 each), `test_wrong_or_missing_token_forbidden` (403), `test_domain_is_normalised` (`STATUS.Example.com.:443` matches `status.example.com`).
- [ ] **Step 2: Run** `php artisan test --filter=TlsAllowedTest`. Expected: FAIL (404 route not found).
- [ ] **Step 3: Implement** controller and route. An unset token in config must deny everything (403), not allow.
- [ ] **Step 4: Run** tests and Pint. Expected: PASS.
- [ ] **Step 5: Commit** `feat: add internal TLS ask endpoint for custom domains`.

### Task 3: API image (`kule/Dockerfile`)

**Files:**
- Create: `Dockerfile`, `deploy/php/php.ini`, `deploy/php/entrypoint.sh`, `.dockerignore`

**Interfaces:**
- Produces: image `ghcr.io/onurkacmaz/kule-api` (name used in Tasks 5 and 7) that runs `php-fpm` by default; `queue` and `scheduler` services override `command`. Entrypoint caches config/routes/events when `APP_ENV=production`. `public/` is copied to a named volume path `/var/www/html/public` that Caddy mounts read-only.

- [ ] **Step 1:** Multi-stage build: composer stage (`composer install --no-dev --optimize-autoloader`, needs the PHP extensions the app uses, including `pdo_pgsql`, `redis`, `intl`, `bcmath`, `pcntl`), runtime stage `php:8.4-fpm` running as non-root.
- [ ] **Step 2: Verify** `docker build -t kule-api:test .` succeeds, then `docker run --rm kule-api:test php -v` shows 8.4, `php -m` lists `pdo_pgsql` and `redis`, and `docker run --rm -e APP_KEY=base64:$(openssl rand -base64 32) kule-api:test php artisan about` runs.
- [ ] **Step 3: Commit** `build: add production Dockerfile for the API`.

### Task 4: Frontend image (`kule-fe/Dockerfile`)

**Files:**
- Create: `Dockerfile`, `.dockerignore`
- Modify: `next.config.ts` (add `output: "standalone"`; first read the matching guide under `node_modules/next/dist/docs/`)

**Interfaces:**
- Produces: image `ghcr.io/onurkacmaz/kule-web` listening on port 3000, running `node server.js`. Runtime env: `BACKEND_URL`, `APP_HOSTS`, `PADDLE_*`, `TOGUL_*`. Build args for the `NEXT_PUBLIC_*` values (they are read at build time).

- [ ] **Step 1:** Add standalone output; run `npm run build` and confirm `.next/standalone/server.js` exists.
- [ ] **Step 2:** Multi-stage Dockerfile (deps, build, runner with `public/` and `.next/static` copied next to the standalone server, non-root user).
- [ ] **Step 3: Verify** `docker build` then `docker run -p 3000:3000 -e BACKEND_URL=http://host.docker.internal:8000 kule-web:test` and `curl -sI localhost:3000` returns a 2xx/3xx.
- [ ] **Step 4: Run** `npm run lint && npm run typecheck && npm test` (use the actual script names in `package.json`). Expected: pass.
- [ ] **Step 5: Commit** `build: add production Dockerfile and standalone output`.

### Task 5: Production compose and Caddyfile

**Files:**
- Create in `kule/deploy/`: `compose.prod.yaml`, `Caddyfile`, `.env.prod.example`

**Interfaces:**
- Consumes: images from Tasks 3 and 4; ask URL from Task 2.
- Produces: services `caddy`, `app`, `queue`, `scheduler`, `web`, `postgres`, `valkey`; service names `app` and `web` are what Task 7 deploys; `postgres` service name is what Task 6 backs up.

Requirements: `postgres:18` with a named volume and healthcheck; `valkey/valkey` with `maxmemory` and a password; `app` depends on healthy postgres and valkey; `queue` runs `php artisan queue:work --tries=3 --max-time=3600` with `stop_grace_period: 60s`; `scheduler` runs `php artisan schedule:work`; all with `restart: unless-stopped` and the memory limits from Global Constraints; only `caddy` publishes ports. Caddyfile: global `on_demand_tls { ask http://app/internal/tls-allowed?token=... }` pointing at the API (a small internal vhost or php_fastcgi route reachable only from the Docker network, not from outside); static site blocks for the API host (`php_fastcgi app:9000`, root = shared `public` volume) and the FE hosts (`reverse_proxy web:3000`); a catch-all `https://` block with `tls { on_demand }` proxying to `web:3000`. Hostnames come from env variables, not hardcoded.

- [ ] **Step 1:** Write the three files.
- [ ] **Step 2: Verify** `docker compose -f deploy/compose.prod.yaml --env-file deploy/.env.prod.example config` exits 0, and `docker run --rm -v $PWD/deploy/Caddyfile:/etc/caddy/Caddyfile caddy:2 caddy validate --config /etc/caddy/Caddyfile` prints "Valid configuration".
- [ ] **Step 3: Smoke test locally** with test images and local env: `up -d`, wait for health, `curl` the API `/up` through Caddy (internal TLS or `http://localhost`) returns 200, and `ask` returns 404 for `random.example.com`.
- [ ] **Step 4: Commit** `build: add production compose and Caddyfile`.

### Task 6: Backups and restore test

**Files:**
- Create: `kule/deploy/backup.sh`, `kule/deploy/restore-test.sh`, `kule/deploy/cron.d/kule-backup`

**Interfaces:**
- Consumes: compose service `postgres`; an rclone remote named by env `BACKUP_REMOTE` (e.g. `storagebox:kule-backups`).
- Produces: `backup.sh` writes `kule-YYYYmmdd-HHMMSS.dump`, uploads it, then prunes remote files older than 14 days. `restore-test.sh <dumpfile>` restores into a scratch database and prints row counts of a few key tables.

- [ ] **Step 1:** `backup.sh` with `set -euo pipefail`. Prune only after a successful upload. Log to syslog.
- [ ] **Step 2: Verify** against the local smoke-test stack: run `backup.sh` with a local rclone remote (`local` backend), the dump file exists and is non-empty; then break the upload path and confirm exit code is non-zero and nothing was pruned.
- [ ] **Step 3: Verify** `restore-test.sh` on that dump prints counts and drops the scratch database.
- [ ] **Step 4: Commit** `ops: add nightly Postgres backup and restore test`.

### Task 7: GitHub Actions deploy (both repos)

**Files:**
- Modify: `kule/.github/workflows/ci.yml` (replace the `deploy` job that triggers the Laravel Cloud hook)
- Modify: `kule-fe/.github/workflows/ci.yml` (replace its `deploy` job)

**Interfaces:**
- Consumes: image names from Tasks 3-4, compose file path `/opt/kule/compose.prod.yaml` on the VPS, secrets `VPS_HOST`, `VPS_USER`, `VPS_SSH_KEY`.
- Produces: on push to `main` after checks pass: build and push `ghcr.io/onurkacmaz/<image>:<sha>` and `:latest`, SSH to the VPS, then:
  - API: `docker compose pull app queue scheduler`, run `docker compose run --rm app php artisan migrate --force`, and only if that succeeds `up -d app queue scheduler`.
  - FE: `docker compose pull web && docker compose up -d web`.

Keep the existing `concurrency: deploy-production` group and the fork guard. Use `docker/build-push-action` with GHA cache; FE passes the `NEXT_PUBLIC_*` values as build args from repository variables.

- [ ] **Step 1:** Edit both workflows. Remove `LARAVEL_CLOUD_DEPLOY_HOOK` usage.
- [ ] **Step 2: Verify** with `actionlint` (or `gh workflow view`) that both files parse. Real execution happens in Task 9 against the live VPS.
- [ ] **Step 3: Commit** in each repo: `ci: deploy to the Hetzner VPS instead of Laravel Cloud`.

### Task 8: Server bootstrap

**Files:**
- Create: `kule/deploy/server-setup.sh`, `kule/deploy/README.md` (how to rebuild the server from scratch)

**Interfaces:**
- Produces: a VPS with Docker, `ufw` (22/80/443), fail2ban, unattended-upgrades, SSH key login only, 2 GB swap, a `deploy` user in the docker group, `/opt/kule/` containing the compose file, Caddyfile and `.env`, and the cron entry for backups.

- [ ] **Step 1:** Write the script idempotently (safe to re-run).
- [ ] **Step 2 (needs the owner):** Get the server IP and a root SSH key. Run the script on the VPS. **Confirm with the owner before running anything on the server.**
- [ ] **Step 3: Verify** from outside: `nmap` (or `nc`) shows only 22/80/443 open; `ssh` with a password is refused; `docker compose version` works for the deploy user.
- [ ] **Step 4: Commit** `ops: add server bootstrap script and runbook`.

### Task 9: Cutover (done together with the owner)

**Files:**
- Create: `kule/deploy/CUTOVER.md` (the checklist below, with the real hostnames filled in)

**Needs from the owner first:** production hostnames and DNS access, the Laravel Cloud environment variables (to build the VPS `.env`, including `STATUS_PAGE_DOMAIN_CNAME_TARGET`), backup destination.

**Important:** existing customers' custom domains currently CNAME to the Laravel Cloud target. If `STATUS_PAGE_DOMAIN_CNAME_TARGET` is a hostname Kule controls, repoint that one record. If it is a Laravel Cloud hostname, every customer must change their CNAME, and the owner needs a communication plan before the cutover.

- [ ] **Step 1:** Fill the VPS `.env` from the Laravel Cloud variables; set `STATUS_PAGE_DOMAIN_PROVISIONER=caddy`, `TLS_ASK_TOKEN`, `TRUSTED_PROXIES` (Docker network range), new `BACKEND_URL`.
- [ ] **Step 2:** Push to `main`; confirm both deploy jobs go green and the stack comes up on the VPS with an empty database. Test on a temporary hostname.
- [ ] **Step 3:** A day ahead: lower DNS TTLs. Drain the queue.
- [ ] **Step 4 (window, ~10-20 min):** Laravel Cloud app to maintenance mode, `pg_dump` from Laravel Cloud Postgres, restore to the VPS, `php artisan migrate --force`, compare row counts of key tables between source and target, switch DNS, update Paddle/Stripe webhook URLs.
- [ ] **Step 5: Verify** login, a status page on the main domain, a status page on a real custom domain (certificate issued, page renders), a queued job processes, `schedule:list` shows the 4 commands, a webhook from Paddle/Stripe sandbox arrives.
- [ ] **Step 6:** Run `backup.sh` once on the server and run `restore-test.sh` on that dump. Take a Hetzner snapshot.
- [ ] **Step 7:** After several stable days and a successful nightly backup: delete the Laravel Cloud resources.
