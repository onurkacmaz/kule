<?php

namespace Features\Mcp\Operations;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Infrastructure\Tenant\TenantContext;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

final readonly class NamedOperation
{
    public function __construct(private Router $router, private Application $app) {}

    public function run(array $operation, Organization $organization, User $actor, array $arguments): array
    {
        if (isset($operation['handler'])) {
            return $this->app->make($operation['handler'])->{$operation['handler_method'] ?? '__invoke'}($organization, $actor, $arguments);
        }

        return $this->runRoute($operation, $organization, $actor, $arguments);
    }

    public function parameters(array $operation, Organization $organization, User $actor, array $arguments): array
    {
        $parameters = [];

        foreach ($operation['params'] ?? [] as $parameter => $argument) {
            $value = match ($argument) {
                '@organization' => $organization->id,
                '@actor' => $actor->id,
                default => $arguments[$argument] ?? null,
            };

            abort_unless(is_string($value) || is_int($value), 422);
            $parameters[$parameter] = $value;
        }

        return $parameters;
    }

    private function supports(Route $route, string $scope): bool
    {
        $middleware = $route->gatherMiddleware();
        $authenticated = in_array('auth:sanctum', $middleware, true);

        if (! str_starts_with($route->uri(), 'api/v1/')) {
            return false;
        }

        if ($authenticated && in_array('tenant.required', $middleware, true)) {
            return true;
        }

        return match ([$route->getName(), $route->methods()[0], $scope]) {
            ['api.v1.plans.index', 'GET', 'billing.read'],
            ['api.v1.plans.show', 'GET', 'billing.read'] => true,
            ['api.v1.user', 'GET', 'account.read'],
            ['api.v1.auth.profile.update', 'PUT', 'account.write'] => $authenticated,
            default => false,
        };
    }

    private function runRoute(array $operation, Organization $organization, User $actor, array $arguments): array
    {
        $registered = $this->router->getRoutes()->getByName($operation['route']);
        abort_unless($registered !== null && $this->supports($registered, $operation['scope']), 409);

        $route = clone $registered;
        $route->flushController();
        $parameters = $this->parameters($operation, $organization, $actor, $arguments);
        $uri = route($operation['route'], $parameters, absolute: false);
        $body = array_diff_key($arguments, array_flip($operation['params'] ?? []));
        if ($registered->getName() === 'api.v1.auth.profile.update') {
            $body = array_intersect_key($body, ['name' => true, 'locale' => true]);
        }

        $method = $route->methods()[0];
        $outer = $this->app->make('request');
        $request = Request::create($uri, $method, $body, server: [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_ORGANIZATION_ID' => $organization->id,
            'REMOTE_ADDR' => $outer->ip(),
        ]);
        if (! $route->matches($request)) {
            abort(404);
        }

        $route->bind($request);
        $request->setRouteResolver(fn () => $route);
        $currentOrganization = TenantContext::getOrganization();
        $currentUser = TenantContext::getUser();
        $previousGuard = Auth::getDefaultDriver();
        $guard = Auth::guard('mcp-operation');
        $middleware = $this->router->resolveMiddleware($route->gatherMiddleware(), [
            ...$route->excludedMiddleware(), 'auth:sanctum', 'rate.limit',
        ]);

        try {
            $this->app->instance('request', $request);
            $guard->setUser($actor);
            Auth::shouldUse('mcp-operation');
            $request->setUserResolver(fn () => $actor);
            $response = (new Pipeline($this->app))->send($request)->through($middleware)->then(
                fn (Request $request) => $this->router->prepareResponse($request, $route->run())
            );
        } finally {
            $guard->forgetUser();
            Auth::shouldUse($previousGuard);
            $this->app->instance('request', $outer);
            TenantContext::setOrganization($currentOrganization);
            TenantContext::setUser($currentUser);
        }

        if ($response->getStatusCode() >= 400) {
            throw new HttpException($response->getStatusCode());
        }

        if ($response->getStatusCode() === Response::HTTP_NO_CONTENT) {
            return [];
        }

        abort_unless($response instanceof JsonResponse, 409);
        $data = $response->getData(true);

        return is_array($data) ? $data : [];
    }
}
