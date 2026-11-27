<?php

namespace Features\Monitoring\Shared\Support;

use Closure;
use RuntimeException;
use Throwable;

/**
 * Checks the standard gRPC health service over HTTP/2 without the gRPC
 * extension. A transport can be injected to test the wire protocol.
 */
class GrpcProbe
{
    private readonly ?Closure $transport;

    public function __construct(
        private readonly NetworkProbe $network,
        ?callable $transport = null,
    ) {
        $this->transport = $transport === null ? null : Closure::fromCallable($transport);
    }

    public function check(string $host, int $port, bool $tls, ?string $service, int $timeout): CheckResult
    {
        $ip = $this->network->publicAddress($host);

        if ($ip === null) {
            return CheckResult::down('The host is not a public address or does not resolve.');
        }

        $startedAt = hrtime(true);
        $elapsed = fn (): int => (int) round((hrtime(true) - $startedAt) / 1_000_000);
        $request = $this->healthRequest($service);
        $transport = $this->transport ?? $this->send(...);

        try {
            $response = $transport($host, $ip, $port, $tls, $request, $timeout);

            return $this->evaluate($response, $elapsed());
        } catch (Throwable $exception) {
            return CheckResult::down('gRPC check failed: '.$exception->getMessage(), null, $elapsed());
        }
    }

    /**
     * @return array{body: string, trailers: array<string, string>, http_status?: int}
     */
    private function send(string $host, string $ip, int $port, bool $tls, string $body, int $timeout): array
    {
        if (! function_exists('curl_init')) {
            throw new RuntimeException('The curl extension is not available.');
        }

        $version = $tls ? CURL_HTTP_VERSION_2TLS : CURL_HTTP_VERSION_2_PRIOR_KNOWLEDGE;
        $urlHost = str_contains($host, ':') ? "[{$host}]" : $host;
        $url = ($tls ? 'https' : 'http')."://{$urlHost}:{$port}/grpc.health.v1.Health/Check";
        $headers = [];
        $curl = curl_init($url);

        if ($curl === false) {
            throw new RuntimeException('The HTTP/2 client could not be initialized.');
        }

        $options = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min($timeout, 10),
            CURLOPT_HTTP_VERSION => $version,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => (string) config('monitoring.user_agent'),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/grpc',
                'TE: trailers',
                'Grpc-Accept-Encoding: identity',
            ],
            CURLOPT_HEADERFUNCTION => function ($handle, string $line) use (&$headers): int {
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $headers[strtolower(trim($name))] = trim($value);
                }

                return strlen($line);
            },
        ];

        // Pin curl to the address checked by the SSRF guard while retaining
        // the host name for TLS verification and the HTTP Host header.
        if (! filter_var($host, FILTER_VALIDATE_IP)) {
            $address = str_contains($ip, ':') ? "[{$ip}]" : $ip;
            $options[CURLOPT_RESOLVE] = ["{$host}:{$port}:{$address}"];
        }

        curl_setopt_array($curl, $options);

        try {
            $response = curl_exec($curl);

            if ($response === false) {
                throw new RuntimeException(curl_error($curl));
            }

            return [
                'body' => $response,
                'trailers' => $headers,
                'http_status' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
            ];
        } finally {
            curl_close($curl);
        }
    }

    /**
     * @param  array{body?: string, trailers?: array<string, string>, http_status?: int}  $response
     */
    private function evaluate(array $response, int $responseTime): CheckResult
    {
        $httpStatus = $response['http_status'] ?? 200;

        if ($httpStatus !== 200) {
            return CheckResult::down("gRPC endpoint returned HTTP {$httpStatus}.", $httpStatus, $responseTime);
        }

        $trailers = array_change_key_case($response['trailers'] ?? [], CASE_LOWER);
        $grpcStatus = $trailers['grpc-status'] ?? null;

        if ($grpcStatus === null || ! is_numeric($grpcStatus)) {
            return CheckResult::down('The gRPC status is missing.', $httpStatus, $responseTime);
        }

        if ((int) $grpcStatus !== 0) {
            $code = (int) $grpcStatus;
            $name = self::GRPC_STATUSES[$code] ?? 'UNKNOWN';

            return CheckResult::down("gRPC request failed: {$name} (grpc-status {$code}).", $httpStatus, $responseTime);
        }

        $status = $this->responseStatus($response['body'] ?? '');

        if ($status !== 1) {
            $name = self::HEALTH_STATUSES[$status] ?? 'UNKNOWN';

            return CheckResult::down("gRPC health status: {$name}.", $httpStatus, $responseTime);
        }

        return CheckResult::up($httpStatus, $responseTime);
    }

    private function healthRequest(?string $service): string
    {
        $message = $service === null || $service === ''
            ? ''
            : "\x0A".$this->varint(strlen($service)).$service;

        return "\0".pack('N', strlen($message)).$message;
    }

    private function responseStatus(string $body): int
    {
        if (strlen($body) < 5) {
            throw new RuntimeException('Truncated gRPC frame header.');
        }

        $header = unpack('Cflags/Nlength', substr($body, 0, 5));
        $length = (int) $header['length'];

        if ((int) $header['flags'] !== 0) {
            throw new RuntimeException('Compressed gRPC responses are not supported.');
        }

        if (strlen($body) < 5 + $length) {
            throw new RuntimeException('Truncated gRPC frame body.');
        }

        $message = substr($body, 5, $length);
        $offset = 0;

        while ($offset < strlen($message)) {
            $key = $this->readVarint($message, $offset);
            $field = $key >> 3;
            $wire = $key & 7;

            if ($field === 1 && $wire === 0) {
                return $this->readVarint($message, $offset);
            }

            $this->skipField($message, $offset, $wire);
        }

        return 0;
    }

    private function readVarint(string $bytes, int &$offset): int
    {
        $value = 0;
        $shift = 0;

        while (true) {
            if (! isset($bytes[$offset]) || $shift > 63) {
                throw new RuntimeException('Malformed gRPC protobuf response.');
            }

            $byte = ord($bytes[$offset++]);
            $value |= ($byte & 0x7F) << $shift;

            if ($byte < 128) {
                return $value;
            }

            $shift += 7;
        }
    }

    private function skipField(string $message, int &$offset, int $wire): void
    {
        $length = match ($wire) {
            0 => null,
            1 => 8,
            2 => $this->readVarint($message, $offset),
            5 => 4,
            default => throw new RuntimeException('Malformed gRPC protobuf response.'),
        };

        if ($wire === 0) {
            $this->readVarint($message, $offset);

            return;
        }

        if ($offset + $length > strlen($message)) {
            throw new RuntimeException('Malformed gRPC protobuf response.');
        }

        $offset += $length;
    }

    private function varint(int $value): string
    {
        $bytes = '';

        do {
            $byte = $value & 0x7F;
            $value >>= 7;
            $bytes .= chr($value > 0 ? $byte | 0x80 : $byte);
        } while ($value > 0);

        return $bytes;
    }

    private const array GRPC_STATUSES = [
        1 => 'CANCELLED',
        2 => 'UNKNOWN',
        3 => 'INVALID_ARGUMENT',
        4 => 'DEADLINE_EXCEEDED',
        5 => 'NOT_FOUND',
        6 => 'ALREADY_EXISTS',
        7 => 'PERMISSION_DENIED',
        8 => 'RESOURCE_EXHAUSTED',
        9 => 'FAILED_PRECONDITION',
        10 => 'ABORTED',
        11 => 'OUT_OF_RANGE',
        12 => 'UNIMPLEMENTED',
        13 => 'INTERNAL',
        14 => 'UNAVAILABLE',
        15 => 'DATA_LOSS',
        16 => 'UNAUTHENTICATED',
    ];

    private const array HEALTH_STATUSES = [
        0 => 'UNKNOWN',
        1 => 'SERVING',
        2 => 'NOT_SERVING',
        3 => 'SERVICE_UNKNOWN',
    ];
}
