<?php

namespace Features\Monitoring\GetCheckScreenshot\Application;

use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Infrastructure\Tenant\TenantContext;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

#[Group('Monitors')]
class GetCheckScreenshotController
{
    /**
     * The screenshot a failed browser check kept of the page.
     *
     * PNG, at most 200 KB, kept for the retention period of the plan, served
     * only to the organization that owns the monitor.
     */
    public function __invoke(string $monitorId, string $checkId, GetCheckScreenshotHandler $handler): SymfonyResponse
    {
        $path = $handler(
            command: new GetCheckScreenshot(
                organization: TenantContext::getOrganization(),
                monitorId: $monitorId,
                checkId: $checkId,
            )
        );

        $bytes = $path !== null ? Storage::disk('local')->get($path) : null;

        if ($bytes === null) {
            /** @var JsonResponse $missing */
            $missing = response()->json([
                'status' => 'error',
                'message' => __('No screenshot was kept for this check.'),
            ], SymfonyResponse::HTTP_NOT_FOUND);

            return $missing;
        }

        /** @var Response $png */
        $png = response($bytes, 200, [
            'Content-Type' => 'image/png',
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, max-age=60',
        ]);

        return $png;
    }
}
