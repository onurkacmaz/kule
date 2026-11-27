<?php

namespace Features\Monitoring\ReceiveInboundAlert\Application;

use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Infrastructure\Http\ApiError;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

#[Group('Inbound alerts')]
class ReceiveInboundAlertController
{
    private const int MAX_BODY_BYTES = 262144;

    /**
     * Receive an external alert.
     *
     * Public endpoint called by Sentry, Grafana, Datadog or any tool that can
     * post JSON. The token in the URL identifies the monitor; no other
     * authentication is required unless the monitor stores a shared secret.
     * The title of a firing alert becomes the incident cause.
     *
     * @unauthenticated
     */
    public function __invoke(Request $request, string $token, ReceiveInboundAlertHandler $handler): JsonResponse
    {
        // Refuse oversized bodies before they are parsed or recorded.
        if ((int) $request->header('Content-Length', '0') > self::MAX_BODY_BYTES
            || strlen($request->getContent()) > self::MAX_BODY_BYTES) {
            return ApiError::make('The inbound payload is too large.', Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        try {
            $status = $handler(new ReceiveInboundAlert(
                token: $token,
                ip: $request->ip(),
                request: $request,
            ));
        } catch (InvalidArgumentException $e) {
            return ApiError::fromException($e, 403);
        }

        return response()->json([
            'status' => $status,
        ], $status === 'ignored' ? Response::HTTP_OK : Response::HTTP_ACCEPTED);
    }
}
