<?php

namespace Features\StatusPage\GetStatusPageFeed\Application;

use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Response;

#[Group('Status Pages')]
class GetStatusPageFeedController
{
    /**
     * The latest incidents, incident updates and maintenance of a public status page.
     *
     * Password-protected pages have no public feed.
     *
     * @unauthenticated
     */
    public function __invoke(string $slug, GetStatusPageFeedHandler $handler): Response
    {
        return response($handler(new GetStatusPageFeed($slug)), 200, [
            'Content-Type' => 'application/atom+xml; charset=utf-8',
            'Cache-Control' => 'public, max-age='.(int) config('monitoring.status_page_cache_seconds', 30),
        ]);
    }
}
