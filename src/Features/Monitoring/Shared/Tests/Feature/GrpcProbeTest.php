<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Support\GrpcProbe;
use Features\Monitoring\Shared\Support\MonitorProbe;
use Features\Monitoring\Shared\Support\NetworkProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function grpcHealthResponse(int $status): string
{
    $message = "\x08".chr($status);

    return "\0".pack('N', strlen($message)).$message;
}

it('accepts a serving grpc health response', function (): void {
    $request = null;
    $probe = new GrpcProbe(new NetworkProbe, function (string $host, string $ip, int $port, bool $tls, string $body, int $timeout) use (&$request): array {
        $request = [$host, $ip, $port, $tls, $body, $timeout];

        return ['body' => grpcHealthResponse(1), 'trailers' => ['grpc-status' => '0']];
    });

    $result = $probe->check('203.0.113.10', 50051, false, 'acme.Health', 3);

    $protobuf = "\x0A\x0Bacme.Health";
    expect($result->isUp())->toBeTrue()
        ->and($result->responseTimeMs)->toBeInt()
        ->and($request)->toBe(['203.0.113.10', '203.0.113.10', 50051, false, "\0".pack('N', strlen($protobuf)).$protobuf, 3]);
});

it('reports not serving and service unknown grpc responses', function (int $status, string $name): void {
    $probe = new GrpcProbe(new NetworkProbe, fn (): array => ['body' => grpcHealthResponse($status), 'trailers' => ['grpc-status' => '0']]);

    expect($probe->check('203.0.113.10', 50051, true, null, 1)->error)->toContain($name);
})->with([[2, 'NOT_SERVING'], [3, 'SERVICE_UNKNOWN']]);

it('maps grpc trailer errors to status names', function (): void {
    $probe = new GrpcProbe(new NetworkProbe, fn (): array => ['body' => '', 'trailers' => ['grpc-status' => '12']]);

    expect($probe->check('203.0.113.10', 50051, true, null, 1)->error)->toContain('UNIMPLEMENTED');
});

it('reports a truncated grpc frame', function (): void {
    $probe = new GrpcProbe(new NetworkProbe, fn (): array => ['body' => "\0\0\0\0", 'trailers' => ['grpc-status' => '0']]);

    expect($probe->check('203.0.113.10', 50051, false, null, 1)->error)->toContain('Truncated gRPC frame');
});

it('routes grpc monitors through the grpc probe', function (): void {
    $this->app->instance(GrpcProbe::class, new GrpcProbe(new NetworkProbe, fn (): array => [
        'body' => grpcHealthResponse(1),
        'trailers' => ['grpc-status' => '0'],
    ]));

    $monitor = Monitor::factory()->make([
        'type' => 'grpc',
        'host' => '203.0.113.10',
        'port' => 50051,
        'grpc_tls' => false,
    ]);

    expect(app(MonitorProbe::class)->probe($monitor)->isUp())->toBeTrue();
});
