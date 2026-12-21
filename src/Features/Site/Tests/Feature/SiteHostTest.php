<?php

use Tests\TestCase;

uses(TestCase::class);

/**
 * Load the site config afresh with the given addresses in the environment.
 *
 * @param  array<string, string|null>  $env
 * @return array<string, mixed>
 */
function siteConfigWith(array $env): array
{
    $keys = ['SITE_URL', 'FRONTEND_URL', 'FE_URL'];
    $saved = [];

    foreach ($keys as $key) {
        $saved[$key] = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key)];
        $value = $env[$key] ?? null;

        if ($value === null) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
        } else {
            $_ENV[$key] = $_SERVER[$key] = $value;
            putenv("{$key}={$value}");
        }
    }

    try {
        return require base_path('src/Features/Site/Config/site.php');
    } finally {
        foreach ($saved as $key => [$env, $server, $process]) {
            unset($_ENV[$key], $_SERVER[$key]);

            if ($env !== null) {
                $_ENV[$key] = $env;
            }

            if ($server !== null) {
                $_SERVER[$key] = $server;
            }

            putenv($process === false ? $key : "{$key}={$process}");
        }
    }
}

it('derives the bare host from the site address, without scheme or port', function (): void {
    expect(siteConfigWith(['SITE_URL' => 'http://192.168.1.5:8080'])['host'])->toBe('192.168.1.5')
        ->and(siteConfigWith(['SITE_URL' => 'https://status.example.org/'])['host'])->toBe('status.example.org');
});

it('falls back to kule.watch when no address is configured', function (): void {
    expect(siteConfigWith([])['host'])->toBe('kule.watch');
});
