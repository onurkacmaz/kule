# Deploying Kule on a Hetzner VPS

One VPS runs everything: Caddy, the API (`app`, `queue`, `scheduler`), the frontend (`web`), Postgres 18, as Docker Compose services. Images are built in GitHub Actions and pulled by the server.

```
Internet -> caddy (80/443)
              |- API_HOST        -> app (php-fpm), webhooks, heartbeat pings and /up only
              |- FE_HOSTS        -> web (Next.js)
              '- anything else   -> web, certificate on demand (customer custom domains)

internal Docker network: app, queue, queue-browser, scheduler, web, postgres,
                          browser-runner (no published port; only Laravel talks to it)
```

Browser (Playwright) checks are **off until you switch them on**: the `browser-runner`
and `queue-browser` services sit in the compose profile `browser`, so a normal
deploy neither starts them nor needs their settings. The runner (built from
`browser-runner/` in this repository) runs headless Chromium for `type=browser`
monitors. It answers `POST /run` to the Laravel containers only, authenticated
by the shared `BROWSER_RUNNER_TOKEN`; its checks run on the `checks-browser`
queue (the `queue-browser` worker), so a slow page load never delays an HTTP
check. The monitor type stays hidden in the app while `BROWSER_RUNNER_URL` is
empty.

Two independent SSRF layers keep customer pages from reaching anything but the
public internet: the runner's own network guard (every request, redirects and
subresources included) and the host firewall rules in `DOCKER-USER`, which deny
the runner's egress to RFC 1918, link-local and metadata ranges and to the
compose network, by its fixed address (172.28.0.20). The second layer matters:
the runner resolves a host name to check it and the browser resolves it again
to load it, so only the firewall closes the DNS rebinding gap.

To switch it on:

1. Install the egress guard on the server first (a fresh server gets it from
   `server-setup.sh`): `sudo bash deploy/install-browser-runner-firewall.sh`
2. The runner image is built by the `Browser runner` workflow (on every change to
   `browser-runner/` on `main`, or run it by hand) and pushed to
   `ghcr.io/onurkacmaz/kule-browser-runner`. Set `KULE_BROWSER_RUNNER_IMAGE` in
   `.env` only to pin another tag; the default is `:latest`.
3. Add to `.env`: `BROWSER_RUNNER_TOKEN` (a long random secret) and
   `BROWSER_RUNNER_URL=http://browser-runner:8085`.
4. Start the services: `docker compose -f compose.prod.yaml --profile browser up -d browser-runner queue-browser`,
   and recreate `app` so it reads the new settings.
5. Check it from the server (the runner publishes no port, but the host reaches its
   fixed address): `BROWSER_RUNNER_URL=http://172.28.0.20:8085 BROWSER_RUNNER_TOKEN=<the token> ./deploy/smoke-browser-runner.sh`
   loads a public page and asserts the cloud metadata address is refused.

Once it is switched on (a `BROWSER_RUNNER_TOKEN` in `.env`), updates are automatic:
the API deploy recreates `queue-browser` with the new API image, and a new runner
image (the `Browser runner` workflow, on `main`) is pulled and the runner recreated
over SSH. Without the token neither does anything.

A browser monitor that fails while the runner is down is recorded as `unknown`
(never as the customer's site being down; the operators' logs get the error
after two consecutive unreachable checks).

## Files

| File | Purpose |
|---|---|
| `compose.prod.yaml` | the stack |
| `Caddyfile` | proxy and on-demand TLS |
| `.env.prod.example` | template for `/opt/kule/.env` (API + compose) |
| `web.env.example` | template for `/opt/kule/web.env` (frontend runtime) |
| `server-setup.sh` | one-off server preparation (incl. the browser runner egress guard) |
| `backup.sh`, `restore-test.sh`, `cron.d/kule-backup` | nightly backup and restore check |
| `smoke-browser-runner.sh` | browser runner smoke test: a public page loads, the metadata address does not |
| `CUTOVER.md` | the migration from Laravel Cloud, step by step |

## Rebuilding the server from nothing

1. Create the VPS (Ubuntu LTS) and point DNS at it.
2. As root: `DEPLOY_SSH_PUBKEY="ssh-ed25519 ..." bash server-setup.sh`. Check you can `ssh deploy@<ip>` in a second terminal.
3. As `deploy`: `docker login ghcr.io`, then put `compose.prod.yaml`, `Caddyfile`, `.env` and `web.env` in `/opt/kule`, install the backup cron, configure rclone.
4. `cd /opt/kule`, then in this order (queue and scheduler need the tables, which live in Postgres): `docker compose -f compose.prod.yaml up -d --wait postgres`, `docker compose -f compose.prod.yaml run --rm app php artisan migrate --force`, `docker compose -f compose.prod.yaml up -d`.
5. Restore the latest backup if this is a recovery: `restore-test.sh` shows how a dump is loaded; for the real database use `pg_restore --clean --if-exists` into `DB_DATABASE`.

## GitHub settings (both repos)

- Secrets: `VPS_HOST`, `VPS_USER` (`deploy`), `VPS_SSH_KEY` (private key), `VPS_KNOWN_HOSTS` (output of `ssh-keyscan <ip>`, checked against the server's real fingerprint).
- Every push to `main` builds the image and deploys it to the VPS. Variable (`kule-fe` only, optional): `NEXT_PUBLIC_APP_NAME`, the product name, `Kule` when unset. The legal details live in `web.env`.

## Day to day

```bash
cd /opt/kule
dc() { docker compose -f compose.prod.yaml "$@"; }
dc ps                         # state
dc logs -f queue              # follow a service
dc run --rm app php artisan tinker
dc exec postgres psql -U "$DB_USERNAME" "$DB_DATABASE"
free -h; docker stats --no-stream   # memory, the thing to watch on 4 GB
```

Each deploy pins the image it deployed (`KULE_API_IMAGE` / `KULE_WEB_IMAGE` in `/opt/kule/.env`), so a plain `docker compose up -d` keeps the running version. A bad deploy: set the previous commit's image in `.env` and `dc up -d --no-deps app queue scheduler` (or `web`). Database migrations are not rolled back automatically.

## Notes

- `API_HOST` is not the API browsers use: the frontend calls the API over the internal network (`api.internal:8081`). Caddy lets only the payment provider webhooks, the heartbeat pings and the `/up` health check through on `API_HOST`, and answers 404 to everything else. A new endpoint that outside services must call has to be added to the `@public` matcher in the `Caddyfile`.
- Postgres publishes no ports. Reach it with `docker compose exec`.
- Cache, queue and sessions use the database, as they did on Laravel Cloud. There is no Redis/Valkey; if it is ever added, switch `CACHE_STORE` / `QUEUE_CONNECTION` / `SESSION_DRIVER` deliberately (queued jobs and sessions do not carry over).
- Backups: `backup.sh` runs nightly (03:15 UTC), keeps 14 days off-server and 3 days locally. Run `restore-test.sh <dump>` now and then.

### Remote MCP

Laravel MCP is disabled by default. On staging, point the MCP DNS name at Caddy and set `MCP_HOST` when it differs from `mcp.kule.watch`. Set `MCP_SERVER_ORIGIN` to the matching HTTPS origin in both the application and web environments. Keep `FRONTEND_URL` set to the same-site dashboard origin.

Provide stable Passport RSA keys using `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY` in the application secret environment, or use `php artisan passport:keys` against persistent Laravel storage. Back up the keys with other service secrets. Run the normal migrations before setting `MCP_ENABLED=true`. If needed, verify existing customer payments with `php artisan subscriptions:reconcile-mcp-payments --dry-run` before persisting the verification results.

Configure `MCP_REDIRECT_DOMAINS` and `MCP_REDIRECT_SCHEMES` with the intended clients' verified callback origins and schemes. Validate the OAuth flow from those clients on staging. Caddy exposes only protocol and OAuth paths on the MCP host. The dashboard talks to its internal API as usual. Set `MCP_ENABLED=false` to turn off remote entry points.
