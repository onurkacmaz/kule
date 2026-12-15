<?php

namespace Features\Mcp\Auth\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireMcpEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('kule-mcp.enabled'), 404);

        return $next($request);
    }
}
