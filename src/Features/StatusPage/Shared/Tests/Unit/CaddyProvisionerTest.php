<?php

use Features\StatusPage\Shared\Support\CustomDomains\CaddyProvisioner;
use Features\StatusPage\Shared\Support\CustomDomains\DnsResolver;
use Tests\TestCase;

uses(TestCase::class);

function caddyDns(array $cnames): DnsResolver
{
    return new class($cnames) extends DnsResolver
    {
        /** @param array<string, list<string>> $cnames */
        public function __construct(private array $cnames) {}

        public function cname(string $host): array
        {
            return $this->cnames[$host] ?? [];
        }
    };
}

it('is ready when the CNAME points to the target, ignoring case and a trailing dot', function (): void {
    $provisioner = new CaddyProvisioner(caddyDns(['status.acme.com' => ['domains.kule.watch']]), 'Domains.Kule.Watch.');

    expect($provisioner->find('status.acme.com'))
        ->id->toBe('status.acme.com')
        ->ready->toBeTrue()
        ->failed->toBeFalse();
});

it('is not ready without a CNAME record and does not throw', function (): void {
    $provisioner = new CaddyProvisioner(caddyDns([]), 'domains.kule.watch');

    expect($provisioner->create('status.acme.com'))
        ->id->toBe('status.acme.com')
        ->ready->toBeFalse()
        ->failed->toBeFalse();
});

it('is not ready when the CNAME points elsewhere', function (): void {
    $provisioner = new CaddyProvisioner(caddyDns(['status.acme.com' => ['other.example.net']]), 'domains.kule.watch');

    expect($provisioner->find('status.acme.com')->ready)->toBeFalse();
});

it('does not know a provider id that is not a domain name, so the manager creates it afresh', function (): void {
    $provisioner = new CaddyProvisioner(caddyDns([]), 'domains.kule.watch');

    // Ids left over from the Laravel Cloud provisioner are not host names.
    expect($provisioner->find('cloud-domain-123'))->toBeNull()
        ->and($provisioner->find('01hxyzulid0000000000000000'))->toBeNull();

    $provisioner->delete('cloud-domain-123');
});

it('normalises DNS answers: uppercase and trailing dot', function (): void {
    $resolver = new class extends DnsResolver
    {
        public function cname(string $host): array
        {
            return parent::normaliseCnames(['Domains.Kule.Watch.', '']);
        }
    };

    expect($resolver->cname('x'))->toBe(['domains.kule.watch']);
});
