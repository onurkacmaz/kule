<?php

use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\App;

beforeEach(function (): void {
    config(['app.name' => 'Kule', 'app.frontend_url' => 'https://kule.watch']);
});

function renderVerifyEmail(): string
{
    $user = User::factory()->make();
    $user->id = '01a15feb-14ea-71b0-a04d-cc4b45b168c8';

    return (string) (new VerifyEmail)->toMail($user)->render();
}

it('brands e-mails and links their header and footer to the frontend', function (): void {
    $html = renderVerifyEmail();

    expect($html)
        ->toContain(asset('images/email/logo.png'))
        ->toMatch('/>kule<span class="brand-dot"[^>]*>\.<\/span><\/a>/')
        ->toContain('href="https://kule.watch"')
        ->toContain('kule.watch</a>')
        ->toContain('Uptime checks, alerts and status pages.')
        ->toContain('© '.date('Y').' Kule.');
});

it('falls back to the API address when no frontend is configured', function (): void {
    config(['app.frontend_url' => null]);

    expect(renderVerifyEmail())->toContain('href="'.rtrim((string) config('app.url'), '/').'"');
});

it('translates the footer', function (): void {
    App::setLocale('tr');

    expect(renderVerifyEmail())
        ->toContain('Çalışırlık kontrolleri, uyarılar ve durum sayfaları.')
        ->toContain('Tüm hakları saklıdır.');
});

it('keeps the plain-text version free of HTML', function (): void {
    $user = User::factory()->make();
    $user->id = '01a15feb-14ea-71b0-a04d-cc4b45b168c8';
    $message = (new VerifyEmail)->toMail($user);
    $text = (string) app(Markdown::class)->renderText($message->markdown, $message->data());

    expect($text)
        ->toContain('Kule: https://kule.watch')
        ->toContain('Uptime checks, alerts and status pages.')
        ->not->toContain('<table');
});
