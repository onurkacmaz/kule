<?php

namespace Features\Mcp\Auth\Http;

use App\Models\User;
use Closure;
use Features\Mcp\Auth\Passport\McpPassportLifecycle;
use Illuminate\Http\Request;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\ResourceServer;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final readonly class RequireMcpBearer
{
    public function __construct(
        private ResourceServer $server,
        private McpPassportLifecycle $lifecycle,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->bearerToken()) {
            return $this->unauthorized();
        }

        try {
            $verified = $this->server->validateAuthenticatedRequest(app(ServerRequestInterface::class));
            $id = $verified->getAttribute('oauth_access_token_id');
            $userId = $verified->getAttribute('oauth_user_id');
            $scopes = $verified->getAttribute('oauth_scopes');

            if (! is_string($id) || ! is_string($userId) || ! is_array($scopes) || ! in_array('mcp:use', $scopes, true)) {
                return $this->unauthorized();
            }

            $actor = User::query()->find($userId);
            $token = Passport::token()->newQuery()->find($id);

            if ($actor === null || $token === null) {
                return $this->unauthorized();
            }

            $connection = $this->lifecycle->resolve($actor, $token);
        } catch (OAuthServerException|HttpExceptionInterface) {
            return $this->unauthorized();
        }

        $request->attributes->set('kule_mcp_actor', $actor);
        $request->attributes->set('kule_mcp_connection_id', $connection->id);

        return $next($request);
    }

    private function unauthorized(): Response
    {
        return response()->json(['error' => 'invalid_token'], 401, [
            'WWW-Authenticate' => 'Bearer resource_metadata="'.config('kule-mcp.origin').'/.well-known/oauth-protected-resource/mcp"',
            'Cache-Control' => 'no-store',
        ]);
    }
}
