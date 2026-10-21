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
     * identifies the monitor. No authentication is required.
     *
     * @unauthenticated
     */
    public function __invoke(Request $request, string $token, ReceiveHeartbeatHandler $handler): JsonResponse
    {
        try {
            $recorded = $handler(
                command: new ReceiveHeartbeat(
                    token: $token,
                    ip: $request->ip(),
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
