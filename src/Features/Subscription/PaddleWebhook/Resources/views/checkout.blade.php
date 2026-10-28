@extends('site::layout')

@section('title', config('app.name').' checkout')

@push('head')
    <meta name="robots" content="noindex">
    <script src="https://cdn.paddle.com/paddle/v2/paddle.js"></script>
@endpush

@section('content')
    <h1>{{ config('app.name') }} checkout</h1>
    <p>{{ config('app.name') }} is uptime monitoring for websites, APIs and cron jobs, with alerting and public status pages.</p>
    <p>Your secure checkout opens on this page. Payments are processed by Paddle.com, our merchant of record.</p>
    <noscript><p>Checkout needs JavaScript. Turn it on and reload this page.</p></noscript>
    <p><a href="{{ $cancelUrl }}">{{ __('Back') }}</a></p>
@endsection

@push('scripts')
    <script>
        @if ($sandbox)
            Paddle.Environment.set('sandbox');
        @endif
        Paddle.Initialize({
            token: @json($token),
            checkout: { settings: { successUrl: @json($successUrl) } },
            eventCallback: function (event) {
                if (event.name === 'checkout.closed') {
                    window.location.href = @json($cancelUrl);
                }
            },
        });
    </script>
@endpush
