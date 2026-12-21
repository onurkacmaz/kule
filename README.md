# Kule

[![GitHub stars](https://img.shields.io/github/stars/onurkacmaz/kule?style=flat)](https://github.com/onurkacmaz/kule/stargazers)
[![License: AGPL-3.0](https://img.shields.io/github/license/onurkacmaz/kule)](LICENSE)
[![Kule](https://kule.watch/api/status-badges/kule)](https://kule.watch/status/kule)

Uptime monitoring, incidents, on-call and status pages, in one app you can run on your own server.

Kule checks your sites and services, opens an incident when one goes down, tells the right person,
and keeps a public status page up to date. The hosted version runs at [kule.watch](https://kule.watch);
this repository is the whole thing, under the AGPL.

## What it does

- **Monitors:** HTTP(S) with keyword and status checks, multi-step API flows, heartbeats for cron
  jobs, TCP, DNS, ping, SMTP, UDP, gRPC, real-browser checks (Playwright), and alerts posted in by
  other tools (Sentry, Grafana, Datadog and anything that can send a webhook).
- **Incidents:** opened and resolved by the checks, with updates, acknowledgement links and
  postmortems. AI summaries and postmortem drafts if you add an Anthropic API key.
- **Alerts:** e-mail, Slack, Discord, Microsoft Teams, Google Chat, Telegram, PagerDuty, Opsgenie,
  browser push and signed webhooks, routed through escalation policies.
- **On-call:** rotations, overrides and a calendar feed per schedule.
- **Status pages:** public or password-protected, grouped components, maintenance windows, e-mail
  subscribers, an Atom feed and status badges.
- **Teams:** organizations, roles and permissions, two-factor auth and passkeys, audit log and an
  API. On kule.watch, an MCP server lets AI assistants work with your monitors.

## Run it yourself

You need a Linux server with Docker and a domain that points at it.

```bash
git clone https://github.com/onurkacmaz/kule.git
cd kule/deploy/selfhost
cp .env.example .env        # set KULE_DOMAIN, ACME_EMAIL, APP_KEY, DB_PASSWORD
docker compose up -d
```

Open `https://<your domain>` and create an account: it becomes your organization, with no limits
on monitors, members or status pages. Upgrades, backups, mail and browser checks are covered in
[docs/SELF_HOSTING.md](docs/SELF_HOSTING.md).

## Rather not run it?

[kule.watch](https://kule.watch) is the same software, hosted. Using it is how you support the
project.

## How it is built

| Part | Where | Stack |
|------|-------|-------|
| API, workers, scheduler | this repository | Laravel 12, PHP 8.4, PostgreSQL |
| Web app | [onurkacmaz/kule-fe](https://github.com/onurkacmaz/kule-fe) | Next.js |
| Browser checks | [`browser-runner/`](browser-runner) | Node, Playwright |

The product lives in `src/Features/Monitoring` and `src/Features/StatusPage`; its API and
internals are described in [docs/UPTIME.md](docs/UPTIME.md). Underneath is
[laravel-saas-boilerplate](https://github.com/onurkacmaz/laravel-saas-boilerplate), documented in
[docs/BOILERPLATE.md](docs/BOILERPLATE.md).

## Contributing

Issues and pull requests are welcome, for both repositories. Start with
[CONTRIBUTING.md](CONTRIBUTING.md); report security problems privately as described in
[SECURITY.md](SECURITY.md).

## License

[GNU AGPL-3.0](LICENSE). The parts that come from laravel-saas-boilerplate are also available
under the MIT License; see [NOTICE](NOTICE).
