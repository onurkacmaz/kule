# Self-hosting Kule

Everything runs from `deploy/selfhost/` with Docker Compose: the API and its workers, the web app,
PostgreSQL, and Caddy in front with automatic HTTPS.

## Requirements

- A Linux server with Docker Engine and the Compose plugin. 2 GB of memory is enough to start;
  add 1 GB if you turn on browser checks.
- A domain (or subdomain) whose DNS A/AAAA record points at the server.
- Ports 80 and 443 open. Caddy uses them to get and renew the Let's Encrypt certificate.

## Install

```bash
git clone https://github.com/onurkacmaz/kule.git
cd kule/deploy/selfhost
cp .env.example .env
```

Fill in the first block of `.env`:

| Key | Value |
|-----|-------|
| `KULE_DOMAIN` | the domain, e.g. `status.example.com` |
| `ACME_EMAIL` | your e-mail, for certificate expiry notices |
| `APP_KEY` | `openssl rand -base64 32 \| sed 's/^/base64:/'` (keep it: it encrypts secrets in the database) |
| `DB_PASSWORD` | `openssl rand -hex 24` |

Then start it:

```bash
docker compose up -d
docker compose ps
```

The `init` service runs the database migrations and seeds roles, permissions and plans, then
exits with code 0. It runs on every `up`; that is safe.

Open `https://<KULE_DOMAIN>` and create the first account. Every organization on a self-hosted
instance is on the **Self-hosted** plan: no limit on monitors, members, status pages or
notification channels, checks as often as every 30 seconds, and a year of check history.

With the default `KULE_REGISTRATION=invite-only`, nobody else can sign up after that first
account, unless you invite them from the organization settings. Set it to `open` only if anyone
who can reach the instance may create an account and run checks from your server.

## Configuration

`.env` holds only what is yours to choose. The rest (database, queue, URLs) is fixed in
`compose.yaml`.

**Mail.** With `MAIL_MAILER=log` nothing is sent: e-mails land in the logs instead. Password
reset and verification links are in `docker compose logs app`; invitations and alerts are sent
from the queue, so they are in `docker compose logs queue`. E-mail alerts and invitations need a real mailer: set
`MAIL_MAILER=smtp` and the `MAIL_*` keys. Signing up does not need e-mail; the address can be
verified later from the link in the log.

**AI summaries.** Set `ANTHROPIC_API_KEY` to get incident summaries and postmortem drafts.

**Browser push.** Generate a key pair with `docker compose run --rm app php artisan webpush:keys`
and set `WEBPUSH_VAPID_PUBLIC_KEY`, `WEBPUSH_VAPID_PRIVATE_KEY` and `WEBPUSH_SUBJECT`.

**User-Agent.** HTTP checks identify as Kule. Set `MONITORING_USER_AGENT` to name your instance.

**Private addresses.** Monitors refuse private and internal addresses (`192.168.x.x`, `10.x.x.x`,
`localhost`, cloud metadata) so that nobody can use your server to look inside your network. To
monitor services on your own network, set `SECURITY_ALLOW_PRIVATE_URLS=true`. Do it only if
everyone with an account on the instance is trusted: they can then also reach the containers of
this stack and anything else the server can reach. Keep `KULE_REGISTRATION=invite-only` with it.

After changing `.env`, apply it with `docker compose up -d`. A plain restart does not re-read the file.

## Browser checks

Browser monitors load pages in a headless Chromium, which runs in its own container. To turn
them on, set `BROWSER_RUNNER_TOKEN` (`openssl rand -hex 32`) and start the profile:

```bash
docker compose --profile browser up -d
```

The runner opens whatever URL a monitor names. It refuses private, loopback and cloud metadata
addresses itself. If people you do not fully trust can create monitors, also install the host
firewall rules that stop the container from reaching anything off the public internet:

```bash
sudo bash ../install-browser-runner-firewall.sh
```

## Upgrading

Images are published for amd64 and arm64 on every release: `stable` is the newest one, and
each release also has its own tag (`v1.0.0`, ...). The API and the web app are released together
under the same tag. To stay on a release, set `KULE_VERSION` to it in `.env`, and check out the
same tag so `compose.yaml` and the Caddyfile match the images. To upgrade:

```bash
git fetch --tags
git checkout v1.1.0           # the release you move to
docker compose pull
docker compose up -d
```

`init` applies new migrations before the app starts.

## Backups

Everything worth keeping is in PostgreSQL. Take a dump:

```bash
docker compose exec -T postgres pg_dump -U kule -Fc kule > kule-$(date +%F).dump
```

Copy it off the server, and keep `.env` (above all `APP_KEY`) with it. To restore into a fresh
install:

```bash
docker compose up -d postgres
docker compose exec -T postgres pg_restore -U kule -d kule --clean --if-exists < kule-2026-12-21.dump
docker compose up -d
```

Browser check screenshots live in the `storage` volume. They are short-lived and need no backup.

## An organization created before self-hosted mode

Organizations get the Self-hosted plan when they are created. One created on an instance that
did not run this stack yet stays on its old plan. Move it by hand:

```bash
docker compose exec app php artisan subscriptions:grant-plan <organization id> self-hosted
```

## What the hosted service has and this does not

- **Custom domains for status pages.** Status pages are served on your `KULE_DOMAIN`.
- **The MCP server for AI assistants.** It runs on its own host on kule.watch.
- **Billing.** There is nothing to buy; plans and billing pages are hidden.
- **SMS and voice alerts.** They need provider credentials, which are not part of this guide.

## Troubleshooting

- `docker compose logs init` shows why a start stopped before the app came up.
- No certificate: check that the DNS record points at this server and that ports 80 and 443 are
  open, then read `docker compose logs caddy`.
- `docker compose exec app php artisan about` prints the configuration the API sees.
- The stack uses the Docker network `172.28.0.0/16`. If your server's own network overlaps it,
  change the subnet and the fixed addresses (`172.28.0.10`, `172.28.0.20`) in `compose.yaml` and
  the Caddyfile together.
