# Cutover: Laravel Cloud to the Hetzner VPS

Fill in the real hostnames before starting. Do the steps in order; each has a check.
Laravel Cloud stays untouched (and running) until the last step, so there is always a way back.

## 0. Before anything: facts to collect

- [ ] Hostnames: API (`API_HOST`), frontend hosts (`FE_HOSTS`, `APP_HOSTS`), the CNAME target customers use (`STATUS_PAGE_DOMAIN_CNAME_TARGET`).
- [ ] **Where do existing customers' custom domains point today?** If `STATUS_PAGE_DOMAIN_CNAME_TARGET` is a hostname we own, only that one DNS record changes at cutover. If it is a Laravel Cloud hostname, every customer must change their CNAME: announce it first and keep Laravel Cloud serving until they have.
- [ ] All Laravel Cloud environment variables, copied into `/opt/kule/.env`. Check `QUEUE_CONNECTION`, `CACHE_STORE`, `SESSION_DRIVER`: `.env.example` mentions RabbitMQ, so confirm what production really uses and whether a RabbitMQ service is needed.
- [ ] Set `STATUS_PAGE_DOMAIN_PROVISIONER=caddy`, `TLS_ASK_TOKEN` (`openssl rand -hex 32`), `TRUSTED_PROXIES=172.28.0.0/16`, and the frontend's `BACKEND_URL=http://api.internal:8081`.
- [ ] Backup destination chosen and `rclone config` done on the server.
- [ ] GitHub secrets and variables from `README.md` set (but **not** `DEPLOY_TARGET=vps` yet).

## 1. Dry run on an empty database

- [ ] Server prepared (`server-setup.sh`), `docker login ghcr.io` done, files and env in `/opt/kule`.
- [ ] `docker compose -f compose.prod.yaml up -d --wait postgres`, then `run --rm app php artisan migrate --force`, then `up -d` (queue and scheduler crash-loop until the tables exist).
- [ ] Reach the stack on a temporary hostname (or with `curl --resolve`): `/up` returns 200, the frontend renders.
- [ ] Run `backup.sh`, then `restore-test.sh` on its dump.
- [ ] **Custom domain certificate:** create a status page with a custom domain you own (CNAME to the target, TXT challenge), wait for it to turn `active`, open `https://<domain>`: certificate issued, page renders. Then ask for a domain nobody owns: no certificate (`docker compose logs caddy` shows the ask denied it).
- [ ] Memory check under a little load: `free -h`, `docker stats --no-stream`.

## 2. A day ahead

- [ ] Lower the TTL of the API, frontend and CNAME-target records to 60 seconds.
- [ ] Tell customers if their CNAME has to change.

## 3. The window (10-20 minutes)

- [ ] Wait until the Laravel Cloud queue is empty, then put the Laravel Cloud app in maintenance mode.
- [ ] `pg_dump -Fc` from Laravel Cloud Postgres into a file. Keep this file.
- [ ] Empty the VPS database, then `pg_restore --no-owner --clean --if-exists -d <db>` on the VPS.
- [ ] `docker compose run --rm app php artisan migrate --force` (applies anything newer than the dump).
- [ ] Compare row counts of the biggest tables between source and VPS (`restore-test.sh` prints the list for a dump).
- [ ] Set the GitHub variable `DEPLOY_TARGET=vps` on both repos.
- [ ] Switch DNS to the VPS IP. Update the Paddle/Stripe webhook URLs and any other callback URLs that contain the API host.

## 4. Verify (in this order)

- [ ] Login on the frontend, create and delete something.
- [ ] A status page on the main domain and one on a real custom domain.
- [ ] A queued job runs (`docker compose logs queue`).
- [ ] `docker compose exec queue php artisan schedule:list` lists the 4 scheduled commands.
- [ ] A billing webhook from the provider's sandbox is received.
- [ ] Error tracking (Sentry/Nightwatch) still receives events.
- [ ] `backup.sh` once by hand, `restore-test.sh` on its dump, a Hetzner snapshot taken.

## 5. Afterwards

- [ ] Leave Laravel Cloud running for several days. Roll back = point DNS at Laravel Cloud again and set `DEPLOY_TARGET` back (data written on the VPS since the cutover would have to be carried back by hand).
- [ ] After a few stable days and at least two successful nightly backups, delete the Laravel Cloud resources and raise the DNS TTLs again.
