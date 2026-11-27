<?php

namespace Features\StatusPage\GetStatusPageWidget\Application;

use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;

#[Group('Status Pages')]
class GetStatusPageWidgetController
{
    /**
     * The small public payload consumed by the embeddable status widget.
     *
     * Password-protected pages have no widget. No incident details are exposed.
     *
     * @unauthenticated
     */
    public function __invoke(string $slug, GetStatusPageWidgetHandler $handler): JsonResponse
    {
        return response()->json($handler(new GetStatusPageWidget($slug)), 200, [
            'Access-Control-Allow-Origin' => '*',
            'Cache-Control' => 'public, max-age=60',
        ]);
    }
}
