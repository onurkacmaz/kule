@extends('site::layout')

@section('title', config('app.name').': uptime monitoring for websites, APIs and cron jobs')

@section('content')
    @php($site = config('site.url'))

    <h1>Uptime monitoring for websites, APIs and cron jobs</h1>
    <p>
        {{ config('app.name') }} checks your websites and APIs around the clock, watches your scheduled jobs, alerts your
        team the moment something goes down and keeps your customers informed with public status pages.
    </p>
    <p><a href="{{ $site }}/register">Create a free account</a> or <a href="{{ $site }}">learn more on {{ preg_replace('#^https?://#', '', $site) }}</a>.</p>

    <h2>What it does</h2>
    <ul>
        <li><strong>Monitoring:</strong> HTTP and keyword checks of websites and APIs, TCP, DNS and ping checks, SSL certificate expiry, and heartbeats for cron jobs and background workers.</li>
        <li><strong>Alerting:</strong> e-mail, Slack, Discord, Microsoft Teams, Google Chat, Telegram, PagerDuty, Opsgenie, SMS and voice calls, with escalations and on-call schedules so the right person is told.</li>
        <li><strong>Status pages:</strong> public pages that show your services' status and incident history, on your own domain if you like.</li>
        <li><strong>Teams:</strong> organizations with roles, audit logs and an API.</li>
    </ul>

    <h2>Pricing</h2>
    @if ($plans->isNotEmpty())
        <table>
            <thead>
                <tr><th scope="col">Plan</th><th scope="col">Price</th></tr>
            </thead>
            <tbody>
                @foreach ($plans as $plan)
                    <tr>
                        <td>{{ $plan['name'] }}</td>
                        <td>{{ $plan['price'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
    <p>
        Prices exclude taxes, which are added at checkout. Paid plans are sold and billed by Paddle.com, our merchant of
        record, which handles payments, taxes and invoices. You can cancel at any time.
        See the <a href="{{ $site }}/pricing">pricing page</a> for what each plan includes.
    </p>

    <h2>Policies and contact</h2>
    <ul>
        <li><a href="{{ $site }}/terms">Terms of Service</a></li>
        <li><a href="{{ $site }}/privacy">Privacy Policy</a></li>
        <li><a href="{{ $site }}/refunds">Refund and Cancellation Policy</a></li>
        <li><a href="{{ $site }}/contact">Contact</a>, or write to <a href="mailto:{{ config('site.contact_email') }}">{{ config('site.contact_email') }}</a></li>
    </ul>
@endsection
