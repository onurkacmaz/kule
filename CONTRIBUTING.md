# Contributing

Thanks for taking the time to contribute! Bug reports, feature ideas,
documentation improvements and pull requests are all welcome.

## Ground rules

- Be respectful: this project follows the [Code of Conduct](CODE_OF_CONDUCT.md).
- Report security issues privately, see [SECURITY.md](SECURITY.md).
- Open an issue to discuss larger changes before investing a lot of time.

Kule is two repositories: this one (the API, workers and browser runner) and
[kule-fe](https://github.com/onurkacmaz/kule-fe) (the web app). Issues for both are
tracked here.

By contributing you agree that your contribution is released under the
[GNU AGPL-3.0](LICENSE), like the rest of the project.

## Local setup

```bash
git clone https://github.com/onurkacmaz/kule.git
cd kule
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
```

The test suite runs on an in-memory SQLite database and needs no external service:

```bash
composer test
```

## Project structure

Every capability is a vertical slice under `src/Features/<Module>/<Feature>`:

```
src/Features/Billing/CreateInvoice/
├── Application/        # Command (DTO), Handler, Controller, FormRequest
├── Events/             # Domain events raised by the feature (optional)
├── Providers/          # Service provider: routes, listeners, commands
├── Routes/api.php      # The feature's routes
└── Tests/Feature/      # Pest tests for the feature
```

Scaffold a new slice with `php artisan make:feature Billing:CreateInvoice`, then
register the generated service provider in `bootstrap/providers.php`.

Guidelines:

- Tenant-aware routes use `auth:sanctum`, `tenant.context` and `tenant.required`;
  add `tenant.role:admin` (or `tenant.role:owner`) to anything that changes
  organization-wide state.
- Never trust identifiers coming from the URL or the body: always query through
  the current organization (`TenantContext::getOrganization()->webhooks()->findOrFail($id)`).
- Return API resources instead of raw models so sensitive attributes never leak.
- Keep handlers free of HTTP concerns; controllers translate requests into commands.
- Scramble builds the API documentation by calling every `FormRequest::rules()`
  without a request, so without a tenant. A rule that reads the database must
  cope with `TenantContext::getOrganization()` being `null`: a failing query
  there aborts the surrounding transaction on PostgreSQL and breaks the tests.
- Tests get the system roles from `userInOrganization('owner'|'admin'|'member')`
  and the production defaults from `OrganizationSetting::factory()`; use its
  `randomized()` state only when a test is about arbitrary settings.

## Releases

Releases tag both repositories with the same version (`v1.2.3`) at the same time, so
`KULE_VERSION` names a matching API and web image. A tag builds the self-hosting images; a
pre-release tag (`v1.2.3-rc.1`) never moves `stable`.

## Pull request checklist

1. Add or update tests for your change (`composer test` must pass).
2. Format the code: `composer format` (CI runs `pint --test`).
3. Update the docs (README, docs/UPTIME.md, docs/SELF_HOSTING.md) and the CHANGELOG when behavior or configuration changes.
4. Write a clear description: the problem, the solution and how you tested it.
