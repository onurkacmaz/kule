<?php

use Features\StatusPage\Shared\Support\CustomDomains\LaravelCloudProvisioner;
use Features\StatusPage\Shared\Support\CustomDomains\ProvisioningException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    $this->provisioner = new LaravelCloudProvisioner('https://cloud.test/api', 'api-token', 'env-1');
});

function cloudDomain(string $id, array $attributes = []): array
{
    return ['data' => [
        'id' => $id,
        'type' => 'domains',
        'attributes' => [
            'name' => 'status.acme.com',
            'hostname_status' => 'pending',
            'ssl_status' => 'pending',
            'origin_status' => 'pending',
            'dns_records' => [],
            ...$attributes,
        ],
    ]];
}

it('adds the domain to the environment', function (): void {
    Http::fake(['cloud.test/api/environments/env-1/domains' => Http::response(cloudDomain('dom-1', [
        'dns_records' => ['origin' => ['type' => 'CNAME', 'name' => 'status.acme.com.', 'value' => 'acme.laravel.cloud']],
    ]), 201)]);

    $domain = $this->provisioner->create('status.acme.com');

    expect($domain->id)->toBe('dom-1')
        ->and($domain->ready)->toBeFalse()
        ->and($domain->failed)->toBeFalse()
        ->and($domain->records)->toBe([['type' => 'CNAME', 'name' => 'status.acme.com', 'value' => 'acme.laravel.cloud']]);

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->hasHeader('Authorization', 'Bearer api-token')
        && $request['name'] === 'status.acme.com'
        && $request['verification_method'] === 'real_time'
        && $request['wildcard_enabled'] === false);
});

it('reuses a domain a previous attempt created', function (): void {
    Http::fake([
        'cloud.test/api/environments/env-1/domains?*' => Http::response(['data' => [cloudDomain('dom-1')['data']]]),
        'cloud.test/api/environments/env-1/domains' => Http::response(['message' => 'The name has already been taken.'], 422),
    ]);

    expect($this->provisioner->create('status.acme.com')->id)->toBe('dom-1');
});

it('is ready once the hostname, certificate and origin are verified', function (): void {
    Http::fake(['cloud.test/api/domains/dom-1' => Http::response(cloudDomain('dom-1', [
        'hostname_status' => 'verified', 'ssl_status' => 'verified', 'origin_status' => 'verified',
    ]))]);

    expect($this->provisioner->find('dom-1')->ready)->toBeTrue();
});

it('asks Cloud to verify a domain that is not ready yet', function (): void {
    Http::fake([
        'cloud.test/api/domains/dom-1/verify' => Http::response(cloudDomain('dom-1', [
            'hostname_status' => 'verified', 'ssl_status' => 'verified', 'origin_status' => 'verified',
        ])),
        'cloud.test/api/domains/dom-1' => Http::response(cloudDomain('dom-1')),
    ]);

    expect($this->provisioner->find('dom-1')->ready)->toBeTrue();
    Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/domains/dom-1/verify'));
});

it('keeps the domain as read when the verification request fails', function (): void {
    Http::fake([
        'cloud.test/api/domains/dom-1/verify' => Http::response(['message' => 'Too many attempts.'], 429),
        'cloud.test/api/domains/dom-1' => Http::response(cloudDomain('dom-1')),
    ]);

    expect($this->provisioner->find('dom-1'))->id->toBe('dom-1')->ready->toBeFalse();
});

it('reports failed verifications', function (): void {
    Http::fake(['cloud.test/api/domains/dom-1' => Http::response(cloudDomain('dom-1', ['ssl_status' => 'failed']))]);

    expect($this->provisioner->find('dom-1'))->ready->toBeFalse()->failed->toBeTrue();
});

it('returns null for domains that no longer exist and deletes them quietly', function (): void {
    Http::fake(['cloud.test/api/domains/*' => Http::response(['message' => 'Not found.'], 404)]);

    expect($this->provisioner->find('dom-1'))->toBeNull();
    $this->provisioner->delete('dom-1');

    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE');
});

it('throws on API errors', function (): void {
    Http::fake(['cloud.test/api/domains/dom-1' => Http::response(['message' => 'Server error'], 500)]);

    $this->provisioner->find('dom-1');
})->throws(ProvisioningException::class, 'The hosting provider could not read the domain (500). Server error');

it('needs a token and an environment', function (): void {
    (new LaravelCloudProvisioner('https://cloud.test/api', '', ''))->create('status.acme.com');
})->throws(ProvisioningException::class);

it('flattens the DNS records however they are grouped', function (): void {
    expect(LaravelCloudProvisioner::records([
        'ssl' => [['type' => 'cname', 'name' => '_acme-challenge.status.acme.com', 'value' => 'dcv.cloud']],
        'origin_cname' => ['type' => 'CNAME', 'host' => 'status.acme.com', 'content' => 'acme.laravel.cloud'],
        'pre_verification' => null,
    ]))->toBe([
        ['type' => 'CNAME', 'name' => '_acme-challenge.status.acme.com', 'value' => 'dcv.cloud'],
        ['type' => 'CNAME', 'name' => 'status.acme.com', 'value' => 'acme.laravel.cloud'],
    ]);
});
