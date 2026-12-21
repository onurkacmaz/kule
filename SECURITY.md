# Security Policy

## Supported versions

Security fixes are applied to the `main` branch. Please make sure you are running
the latest version before reporting an issue.

## Reporting a vulnerability

**Please do not open a public GitHub issue for security vulnerabilities.**

Use GitHub's [private vulnerability reporting](https://github.com/onurkacmaz/kule/security/advisories/new)
to send us the details. Include:

- a description of the issue and its impact,
- the steps (or a proof of concept) to reproduce it,
- the affected endpoints, files or versions.

You can expect an acknowledgement within a few days. We will keep you informed
while the fix is prepared and credit you in the release notes unless you prefer
to stay anonymous.

Issues in the web app ([kule-fe](https://github.com/onurkacmaz/kule-fe)) are reported here as well.

## Hardening checklist for deployments

For a self-hosted instance started from `deploy/selfhost`, most of this is already set; see
[docs/SELF_HOSTING.md](docs/SELF_HOSTING.md). For any other deployment:

- Set a strong `APP_KEY` (and optionally `JWT_SECRET`) and keep `APP_DEBUG=false` in production.
- Configure the webhook secret of your payment provider (`STRIPE_WEBHOOK_SECRET`, `PADDLE_WEBHOOK_SECRET` or `POLAR_WEBHOOK_SECRET`) so webhook signatures are verified.
- Keep `WEBHOOKS_ALLOW_PRIVATE_URLS=false` outside of local development.
- Restrict `CORS_ALLOWED_ORIGINS` to your own frontends.
- Run the queue worker and the scheduler (`php artisan schedule:run` every minute).
- Serve the application over HTTPS only.
