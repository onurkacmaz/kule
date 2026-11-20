# Laravel Cloud -> Hetzner VPS migration: design

Date: 2026-11-20
Repos: `kule` (Laravel 12 API), `kule-fe` (Next.js 16)

## Update (2026-11-20, after reading the production env)

Production uses `CACHE_STORE`, `QUEUE_CONNECTION` and `SESSION_DRIVER` all set to `database`, so Valkey is not used. The VPS stack has no Valkey/Redis and keeps the same drivers (no change in behaviour, sessions and queued jobs carry over with the database). Hosts: API `api.kule.watch`, frontend `kule.watch`, customer CNAME target `domains.kule.watch`. Everything below that mentions Valkey is superseded by this note.

## Intent

Laravel Cloud is too expensive for this project. Move both apps, the database and the cache to one Hetzner VPS (2 vCPU, 4 GB RAM, currently empty) and keep the running service behaving the same.

## Goals

- API, frontend, queue worker and scheduler run on the VPS.
- Postgres 18 and Valkey run on the VPS, same major versions as today.
- Customers' custom status page domains keep working with automatic TLS.
- Deploys happen from GitHub Actions on push, no manual steps on the server.
- Nightly off-server database backups, with a restore that has actually been tested.
- The server can be rebuilt from the repos and one `.env` file.

## Non-goals

- High availability, multiple servers, zero-downtime database migration.
- Moving mail, object storage, Paddle/Stripe or Sentry/Nightwatch. They stay where they are.
- Rewriting app code. Only deploy files are added.

## Anti-goals (failure even if it "works")

- Losing data in the cutover or having no tested backup.
- Postgres or Valkey reachable from the internet.
- Out-of-memory kills on a 4 GB box (builds on the server, no swap, no memory limits).
- A server that only exists as hand-typed commands nobody can repeat.

## Constraints and findings

- The scheduler has 4 commands (`routes/console.php`): trial ending, payment grace, GDPR deletions, Sanctum prune. They use `onOneServer()`, which needs a shared cache store (Valkey).
- A queue worker is required. Laravel Cloud ran it for us.
- `kule-fe` treats any host not in `APP_HOSTS` as a customer custom domain. The proxy must issue certificates for those hosts on demand, but only for domains that really belong to a customer (otherwise anyone can make the server request certificates and hit Let's Encrypt limits).
- Custom domains are provisioned through the Laravel Cloud API today (`LaravelCloudProvisioner`, `STATUS_PAGE_DOMAIN_PROVISIONER=laravel_cloud`). That cannot work on the VPS. Added: a `CaddyProvisioner` (a domain is ready when its CNAME points to `STATUS_PAGE_DOMAIN_CNAME_TARGET`) and the `ask` endpoint backed by the `status_pages.custom_domain*` columns. Existing customers' CNAMEs must end up pointing at the VPS; see the plan's Task 9.
- `kule/compose.yaml` is Sail (local dev only). There is no Dockerfile, production compose or deploy workflow yet.
- 4 GB RAM: Next.js builds must happen in CI, not on the VPS.

## Approaches considered

| | Trade-off |
|---|---|
| **A. Docker Compose + Caddy, images built in GitHub Actions** | Reproducible, tracked in git, light on RAM, Caddy gives on-demand TLS. Needs Docker knowledge for first setup. **Chosen.** |
| B. Coolify / Dokploy | Easiest UI, but the panel takes 0.5-1 GB RAM, builds on the same box, on-demand TLS for custom domains is awkward, and it is one more thing to maintain. |
| C. Bare metal (apt + systemd) | Least RAM, but needs third-party apt repos for PHP 8.4 and Postgres 18, and the server cannot be recreated reliably. |

## Design

### Layout

```
Internet -> Caddy (80/443, TLS)
              |-- API host        -> app (php-fpm)
              |-- FE hosts        -> web (Next.js)
              |-- custom domains  -> web (Next.js), on-demand TLS
app, queue, scheduler  -> same API image, different command
postgres:18, valkey    -> internal Docker network only
```

Containers: `caddy`, `app`, `queue`, `scheduler`, `web`, `postgres`, `valkey`.

### Where things live

- `kule/deploy/`: `compose.prod.yaml`, `Caddyfile`, `.env.prod.example`, backup script, server setup notes.
- `kule/Dockerfile` (PHP 8.4, php-fpm) and `kule-fe/Dockerfile` (Next.js standalone output).
- Each repo gets a GitHub Actions workflow: build image, push to GHCR, SSH to the VPS, `docker compose pull <service> && up -d <service>`. The API workflow also runs `php artisan migrate --force` as a one-off before switching.
- On the VPS: `/opt/kule/` holding the compose file, Caddyfile and the real `.env` (never committed).

### Server baseline (my call)

- Ubuntu LTS, SSH keys only, `ufw` allowing 22/80/443, fail2ban, unattended security upgrades.
- 2 GB swap as a safety net.
- Memory limits per container so Postgres cannot starve the app. Starting point: Postgres ~1 GB, app + queue ~1 GB, web ~512 MB, Valkey ~256 MB. Tune after measuring.

### Custom domain TLS (my call)

Caddy `on_demand_tls` with an `ask` endpoint. The endpoint answers 200 only when the host is in `APP_HOSTS` or is a verified customer domain. Whether the API already exposes such a lookup needs checking in the code; if not, add a small internal endpoint, reachable only from the Docker network.

### Backups (my call)

- Nightly `pg_dump` (custom format), compressed, copied off the server with `rclone` to a Hetzner Storage Box or an S3-compatible bucket. Keep 14 days.
- Hetzner VPS weekly snapshot as a second layer.
- A restore into a scratch database is done once during migration and documented.

### Cutover (my call)

1. Build everything on the VPS, deploy with an empty database, test on a temporary hostname.
2. Lower DNS TTL a day ahead.
3. Maintenance window of roughly 10-20 minutes: put Laravel Cloud app in maintenance mode, `pg_dump` from Laravel Cloud Postgres, restore on the VPS, run migrations, bring services up, switch DNS.
4. Keep Laravel Cloud running (not deleted) for a few days as a rollback. Delete only after the VPS has been stable and backups verified.
5. Update Paddle/Stripe webhook URLs, `BACKEND_URL`, `FRONTEND_URL`, `APP_URL`, CORS and Sanctum stateful domains if the hostnames change.

Valkey data (cache, possibly queue/sessions) is not migrated. Jobs still in the queue should be drained before the window starts.

## Left to the builder

- php-fpm + Caddy `php_fastcgi` sharing the `public` volume is my pick; FrankenPHP or Octane are acceptable if simpler.
- Exact memory limits, Postgres tuning values, image tags and healthchecks.
- Whether queue/session drivers in production are Valkey or database: read the current Laravel Cloud environment variables and keep the same.
- The exact `ask` endpoint design.
- Log rotation and basic uptime monitoring (existing Sentry/Nightwatch stay).

## Open items I need from the owner during the build (not blockers for approving this design)

- Production hostnames (API, frontend, `APP_HOSTS`) and DNS provider access.
- Current Laravel Cloud environment variables (to copy into the VPS `.env`).
- Backup destination choice (Hetzner Storage Box or S3-compatible bucket).
