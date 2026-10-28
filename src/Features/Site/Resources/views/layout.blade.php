@php($site = config('site.url'))
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', config('app.name'))</title>
    <meta name="description" content="Kule is uptime monitoring for websites, APIs and cron jobs, with alerting and public status pages.">
    @stack('head')
    <style>
        :root { color-scheme: light dark; --fg: #18181b; --muted: #52525b; --bg: #ffffff; --line: #e4e4e7; --link: #1d4ed8; }
        @media (prefers-color-scheme: dark) {
            :root { --fg: #f4f4f5; --muted: #a1a1aa; --bg: #18181b; --line: #3f3f46; --link: #93c5fd; }
        }
        * { box-sizing: border-box; }
        body { margin: 0; background: var(--bg); color: var(--fg); font: 16px/1.6 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
        main, header, footer { max-width: 44rem; margin: 0 auto; padding: 0 1rem; }
        header { display: flex; align-items: center; justify-content: space-between; gap: 1rem; padding-top: 1.5rem; padding-bottom: 1.5rem; border-bottom: 1px solid var(--line); }
        .brand { font-size: 1.25rem; font-weight: 700; color: var(--fg); text-decoration: none; }
        main { padding-top: 2rem; padding-bottom: 2rem; }
        h1 { font-size: 1.75rem; line-height: 1.25; margin: 0 0 1rem; }
        h2 { font-size: 1.25rem; margin: 2rem 0 0.75rem; }
        p, ul { margin: 0 0 1rem; }
        ul { padding-left: 1.25rem; }
        a { color: var(--link); }
        .muted { color: var(--muted); }
        table { width: 100%; border-collapse: collapse; margin: 0 0 1rem; }
        th, td { text-align: left; padding: 0.5rem 0.5rem 0.5rem 0; border-bottom: 1px solid var(--line); vertical-align: top; }
        footer { padding-top: 1.5rem; padding-bottom: 2rem; border-top: 1px solid var(--line); font-size: 0.9375rem; }
        footer nav { display: flex; flex-wrap: wrap; gap: 0.5rem 1.25rem; margin-bottom: 0.75rem; }
    </style>
</head>
<body>
    <header>
        <a class="brand" href="{{ $site }}">{{ config('app.name') }}</a>
        <a href="{{ $site }}">Go to {{ preg_replace('#^https?://#', '', $site) }}</a>
    </header>

    <main>
        @yield('content')
    </main>

    <footer>
        <nav aria-label="Legal and contact">
            <a href="{{ $site }}/pricing">Pricing</a>
            <a href="{{ $site }}/terms">Terms of Service</a>
            <a href="{{ $site }}/privacy">Privacy Policy</a>
            <a href="{{ $site }}/refunds">Refund and Cancellation Policy</a>
            <a href="{{ $site }}/contact">Contact</a>
        </nav>
        <p class="muted">
            Questions: <a href="mailto:{{ config('site.contact_email') }}">{{ config('site.contact_email') }}</a>.
            Paid plans are sold and billed by Paddle.com, our merchant of record.
        </p>
    </footer>

    @stack('scripts')
</body>
</html>
