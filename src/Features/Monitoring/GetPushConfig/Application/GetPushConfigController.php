<?php

namespace Features\Monitoring\GetPushConfig\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Support\WebPushClient;
use Illuminate\Http\JsonResponse;

#[Group('Push')]
class GetPushConfigController
{
    /**
     * Whether the server can send web push, and the public VAPID key of the
     * browser subscriptions to encrypt the alerts with.
     */
    public function __invoke(): JsonResponse
    {
        $publicKey = (string) config('monitoring.webpush.public_key');

        return response()->json([
            'data' => [
                'enabled' => WebPushClient::enabled(),
                'public_key' => $publicKey === '' ? null : $publicKey,
            ],
            'status' => 'success',
            'message' => __('Push configuration fetched successfully'),
        ]);
    }
}
