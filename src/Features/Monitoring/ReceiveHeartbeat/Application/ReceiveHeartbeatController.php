<?php

namespace Features\Monitoring\ReceiveHeartbeat\Application;

use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Infrastructure\Http\ApiError;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

#[Group('Heartbeats')]
class ReceiveHeartbeatController
{
    /**
     * Send a heartbeat.
     *
     * Public endpoint called by cron jobs and workers on every run; the token
     * identifies the monitor. No authentication is required. A run can also
     * report its start (`/start`, which times it and enforces the monitor's
     * `heartbeat_max_duration_seconds`), its failure (`/fail`) or its exit
     * code (`?exit_code=`, anything but 0 is a failure).
     *
     * @unauthenticated
     */
    public function __invoke(Request $request, string $token, ReceiveHeartbeatHandler $handler, ?string $event = null): JsonResponse
    {
        $exitCode = $request->query('exit_code');

        try {
            $recorded = $handler(
                command: new ReceiveHeartbeat(
                    token: $token,
                    ip: $request->ip(),
                    event: $event ?? 'finish',
                    exitCode: is_numeric($exitCode) ? (int) $exitCode : null,
                )
            );
        } catch (InvalidArgumentException $e) {
            return ApiError::fromException($e, 403);
        }

        return response()->json([
            'status' => 'success',
            'message' => $recorded ? __('Heartbeat received') : __('Monitor is paused; heartbeat ignored'),
        ], Response::HTTP_ACCEPTED);
    }
}
