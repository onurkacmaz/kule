# Deploying Kule on a Hetzner VPS

One VPS runs everything: Caddy, the API (`app`, `queue`, `scheduler`), the frontend (`web`), Postgres 18, as Docker Compose services. Images are built in GitHub Actions and pulled by the server.

```
Internet -> caddy (80/443)
              |- API_HOST        -> app (php-fpm), webhooks, heartbeat pings and /up only
              |- FE_HOSTS        -> web (Next.js)
              '- anything else   -> web, certificate on demand (customer custom domains)
```

## Files

| File | Purpose |
|---|---|
| `compose.prod.yaml` | the stack |
| `Caddyfile` | proxy and on-demand TLS |
| `.env.prod.example` | template for `/opt/kule/.env` (API + compose) |
| `web.env.example` | template for `/opt/kule/web.env` (frontend runtime) |
| `server-setup.sh` | one-off server preparation |
| `backup.sh`, `restore-test.sh`, `cron.d/kule-backup` | nightly backup and restore check |
| `CUTOVER.md` | the migration from Laravel Cloud, step by step |

## Rebuilding the server from nothing

1. Create the VPS (Ubuntu LTS) and point DNS at it.
2. As root: `DEPLOY_SSH_PUBKEY="ssh-ed25519 ..." bash server-setup.sh`. Check you can `ssh deploy@<ip>` in a second terminal.
3. As `deploy`: `docker login ghcr.io`, then put `compose.prod.yaml`, `Caddyfile`, `.env` and `web.env` in `/opt/kule`, install the backup cron, configure rclone.
4. `cd /opt/kule`, then in this order (queue and scheduler need the tables, which live in Postgres): `docker compose -f compose.prod.yaml up -d --wait postgres`, `docker compose -f compose.prod.yaml run --rm app php artisan migrate --force`, `docker compose -f compose.prod.yaml up -d`.
5. Restore the latest backup if this is a recovery: `restore-test.sh` shows how a dump is loaded; for the real database use `pg_restore --clean --if-exists` into `DB_DATABASE`.

## GitHub settings (both repos)

- Secrets: `VPS_HOST`, `VPS_USER` (`deploy`), `VPS_SSH_KEY` (private key), `VPS_KNOWN_HOSTS` (output of `ssh-keyscan <ip>`, checked against the server's real fingerprint).
- Every push to `main` builds the image and deploys it to the VPS. Variables (`kule-fe` only; the repository variable `DEPLOY_TARGET` is no longer used and can be deleted): `NEXT_PUBLIC_APP_NAME`, `NEXT_PUBLIC_LEGAL_COMPANY`, `NEXT_PUBLIC_LEGAL_ADDRESS`, `NEXT_PUBLIC_CONTACT_EMAIL`.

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
