<?php

namespace Features\StatusPage\GetStatusPageBadge\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\StatusPage\Shared\Support\BadgeRenderer;
use Features\StatusPage\Shared\Support\PublicStatusPageAccess;
use Features\StatusPage\Shared\Support\PublicStatusPageBuilder;
use Features\StatusPage\Shared\Support\StatusPageCache;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

#[Group('Status Pages')]
class GetStatusPageBadgeController
{
    /**
     * An SVG badge of a status page, to embed in READMEs and websites.
     *
     * The overall status by default; with `monitor` (an id from the public
     * page), that monitor's status, or its 30-day uptime with
     * `metric=uptime`. Password-protected pages have no badge.
     *
     * @unauthenticated
     */
    public function __invoke(Request $request, string $slug, PublicStatusPageBuilder $builder): Response
    {
        $page = PublicStatusPageAccess::bySlug($slug);

        if ($page->isPrivate()) {
            PublicStatusPageAccess::notFound();
        }

        $data = StatusPageCache::remember($page, fn () => $builder->build($page));
        $label = (string) $request->query('label', $page->title);
        $monitorId = $request->query('monitor');

        if (is_string($monitorId)) {
            $monitor = collect($data['monitors'])->firstWhere('id', $monitorId) ?? PublicStatusPageAccess::notFound();
            $label = (string) $request->query('label', $monitor['name']);

            [$value, $color] = $request->query('metric') === 'uptime'
                ? $this->uptime($monitor['uptime_percentage'])
                : $this->status($monitor['status']);
        } else {
            [$value, $color] = $this->status($data['status']);
        }

        return response(BadgeRenderer::render(mb_strimwidth($label, 0, 40, '…'), $value, $color), 200, [
            'Content-Type' => 'image/svg+xml; charset=utf-8',
            'Cache-Control' => 'public, max-age=60',
        ]);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function status(string $status): array
    {
        return match ($status) {
            'operational' => ['operational', 'green'],
            'degraded', 'degraded_performance' => ['degraded', 'yellow'],
            'maintenance' => ['maintenance', 'blue'],
            'partial_outage' => ['partial outage', 'orange'],
            'outage', 'major_outage' => ['down', 'red'],
            default => ['unknown', 'grey'],
        };
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function uptime(?float $percentage): array
    {
        if ($percentage === null) {
            return ['no data', 'grey'];
        }

        return [rtrim(rtrim(number_format($percentage, 2, '.', ''), '0'), '.').'%', match (true) {
            $percentage >= 99.9 => 'green',
            $percentage >= 99 => 'yellow',
            $percentage >= 95 => 'orange',
            default => 'red',
        }];
    }
}
