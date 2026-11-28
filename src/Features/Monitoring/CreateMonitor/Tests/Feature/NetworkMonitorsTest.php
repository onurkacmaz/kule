<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Support\CheckResult;
use Features\Monitoring\Shared\Support\MonitorProbe;
use Features\Monitoring\Shared\Support\NetworkProbe;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization();
    $this->api = fn () => $this->actingAs($this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

it('creates tcp monitors on public hosts only', function (): void {
    ($this->api)()->postJson('/api/v1/monitors', ['name' => 'Postgres', 'type' => 'tcp', 'host' => '203.0.113.10', 'port' => 5432, 'url' => 'https://ignored.example.com'])
        ->assertCreated()
        ->assertJsonPath('data.type', 'tcp')
        ->assertJsonPath('data.url', null)
        ->assertJsonPath('data.tcp', ['host' => '203.0.113.10', 'port' => 5432])
        ->assertJsonMissingPath('data.request_headers');

    ($this->api)()->postJson('/api/v1/monitors', ['name' => 'Internal', 'type' => 'tcp', 'host' => '10.0.0.5', 'port' => 70000])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['host', 'port']);
});

it('creates dns monitors', function (): void {
    ($this->api)()->postJson('/api/v1/monitors', ['name' => 'MX', 'type' => 'dns', 'host' => 'example.com', 'dns_record_type' => 'MX', 'dns_expected_value' => 'mail.example.com'])
        ->assertCreated()
        ->assertJsonPath('data.dns', ['host' => 'example.com', 'record_type' => 'MX', 'expected_value' => 'mail.example.com']);

    ($this->api)()->postJson('/api/v1/monitors', ['name' => 'Bad', 'type' => 'dns', 'host' => 'not a host', 'dns_record_type' => 'SRV'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['host', 'dns_record_type']);
});

it('probes tcp and dns monitors through the network probe', function (): void {
    $this->app->instance(NetworkProbe::class, new class extends NetworkProbe
    {
        public function tcp(string $host, int $port, int $timeout): CheckResult
        {
            return $port === 5432 ? CheckResult::up(null, 12) : CheckResult::down("Connection to port {$port} failed: refused");
        }

        public function records(string $host, string $type): array
        {
            return $type === 'MX' ? ['mail.example.com'] : [];
        }
    });
    $probe = app(MonitorProbe::class);

    expect($probe->probe(Monitor::factory()->make(['type' => 'tcp', 'host' => 'db.example.com', 'port' => 5432]))->responseTimeMs)->toBe(12)
        ->and($probe->probe(Monitor::factory()->make(['type' => 'tcp', 'host' => 'db.example.com', 'port' => 5433]))->error)->toBe('Connection to port 5433 failed: refused')
        ->and($probe->probe(Monitor::factory()->make(['type' => 'dns', 'host' => 'example.com', 'dns_record_type' => 'MX', 'dns_expected_value' => 'MAIL.example.com.']))->isUp())->toBeTrue()
        ->and($probe->probe(Monitor::factory()->make(['type' => 'dns', 'host' => 'example.com', 'dns_record_type' => 'MX', 'dns_expected_value' => 'other.example.com']))->error)
        ->toBe('The MX records of example.com do not contain "other.example.com" (found mail.example.com).')
        ->and($probe->probe(Monitor::factory()->make(['type' => 'dns', 'host' => 'example.com', 'dns_record_type' => 'A']))->error)->toBe('No A record found for example.com.');
});

it('refuses tcp checks of hosts that resolve to private networks', function (): void {
    expect((new NetworkProbe)->tcp('127.0.0.1', 22, 1)->error)->toBe('The host is not a public address or does not resolve.');
});

it('creates ping monitors on public hosts when the server can ping', function (): void {
    config(['monitoring.ping_binary' => '/bin/sh']);

    ($this->api)()->postJson('/api/v1/monitors', ['name' => 'Router', 'type' => 'ping', 'host' => '203.0.113.1'])
        ->assertCreated()
        ->assertJsonPath('data.type', 'ping')
        ->assertJsonPath('data.url', null)
        ->assertJsonPath('data.ping', ['host' => '203.0.113.1']);

    ($this->api)()->postJson('/api/v1/monitors', ['name' => 'Internal', 'type' => 'ping', 'host' => '192.168.1.1'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['host']);

    ($this->api)()->getJson('/api/v1/monitoring/usage')->assertJsonPath('data.ping_available', true);
});

it('does not offer ping monitors when the server cannot ping', function (): void {
    config(['monitoring.ping_binary' => 'kule-missing-ping', 'monitoring.ping_sockets' => false]);

    ($this->api)()->postJson('/api/v1/monitors', ['name' => 'Router', 'type' => 'ping', 'host' => '203.0.113.1'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['type' => 'Ping monitors are not available on this server.']);

    ($this->api)()->getJson('/api/v1/monitoring/usage')->assertJsonPath('data.ping_available', false);
    expect((new NetworkProbe)->ping('203.0.113.1', 1)->error)->toBe('Ping is not available on the checking server.');

    $this->artisan('monitors:diagnose-ping')
        ->expectsOutputToContain('none: ping monitors are not offered')
        ->assertFailed();
});

it('pings the resolved address with the ping executable and reads the reply time', function (): void {
    config(['monitoring.ping_binary' => '/bin/sh', 'monitoring.ping_sockets' => false]);
    $probe = new class extends NetworkProbe
    {
        public array $pinged = [];

        protected function runPing(string $binary, string $ip, int $timeout): array
        {
            $this->pinged[] = $ip;

            return $ip === '203.0.113.1'
                ? [0, "64 bytes from 203.0.113.1: icmp_seq=1 ttl=57 time=23.6 ms\n", 40]
                : [1, '', 2000];
        }
    };

    expect($probe->ping('203.0.113.1', 2)->responseTimeMs)->toBe(24)
        ->and($probe->ping('203.0.113.2', 2)->error)->toBe('No reply to ping from 203.0.113.2.')
        ->and($probe->ping('127.0.0.1', 2)->error)->toBe('The host is not a public address or does not resolve.')
        ->and($probe->pinged)->toBe(['203.0.113.1', '203.0.113.2']);

    $this->app->instance(NetworkProbe::class, $probe);
    expect(app(MonitorProbe::class)->probe(Monitor::factory()->make(['type' => 'ping', 'host' => '203.0.113.1']))->isUp())->toBeTrue();
});

it('prefers an unprivileged icmp socket and pings through it', function (): void {
    if (! NetworkProbe::canOpenIcmpSocket()) {
        $this->markTestSkipped('This server cannot open ICMP sockets (sockets extension or net.ipv4.ping_group_range).');
    }

    config(['monitoring.ping_binary' => '', 'security.allow_private_urls' => true]);

    expect(NetworkProbe::pingMethod())->toBe('socket')
        ->and((new NetworkProbe)->ping('127.0.0.1', 2)->isUp())->toBeTrue();
});

it('recognises an echo reply with or without the ip header in front of it', function (): void {
    $icmp = fn (int $type, int $sequence): string => pack('CCnnn', $type, 0, 0, 1, $sequence).'kule';
    // The 20-byte IPv4 header BSD and macOS prepend: version 4, header length 5 words.
    $ipHeader = fn (int $words = 5): string => chr(0x40 | $words).str_repeat("\0", ($words * 4) - 1);

    // Linux: the ICMP message alone.
    expect(NetworkProbe::isEchoReply($icmp(0, 77), false, 77))->toBeTrue()
        // macOS: the IP header first, also with options (header of six words).
        ->and(NetworkProbe::isEchoReply($ipHeader().$icmp(0, 77), false, 77))->toBeTrue()
        ->and(NetworkProbe::isEchoReply($ipHeader(6).$icmp(0, 77), false, 77))->toBeTrue()
        // Somebody else's reply, our own request echoed back, and a truncated datagram are not ours.
        ->and(NetworkProbe::isEchoReply($icmp(0, 78), false, 77))->toBeFalse()
        ->and(NetworkProbe::isEchoReply($ipHeader().$icmp(8, 77), false, 77))->toBeFalse()
        ->and(NetworkProbe::isEchoReply($ipHeader().'abc', false, 77))->toBeFalse()
        ->and(NetworkProbe::isEchoReply('', false, 77))->toBeFalse();
});

it('reads an icmpv6 echo reply as it is, never stripping a header', function (): void {
    $reply = pack('CCnnn', 129, 0, 0, 1, 9).'kule';

    expect(NetworkProbe::isEchoReply($reply, true, 9))->toBeTrue()
        ->and(NetworkProbe::isEchoReply(pack('CCnnn', 128, 0, 0, 1, 9).'kule', true, 9))->toBeFalse();
});
