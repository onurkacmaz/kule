<?php

namespace Features\Mcp\Prompts;

use App\Models\Organization;
use App\Models\User;
use Features\Mcp\Connections\Application\AuthorizeConnection;
use Features\Mcp\Connections\Application\AuthorizeToolCall;
use Features\Mcp\Tools\KuleReadTool;
use Features\Monitoring\Shared\Support\OrganizationPreferences;
use Illuminate\Http\Request as HttpRequest;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Prompt;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

abstract class KulePrompt extends Prompt
{
    protected string $permission;

    public function requiredPermission(): string
    {
        return $this->permission;
    }

    public function shouldRegister(HttpRequest $request, AuthorizeConnection $authorize): bool
    {
        $actor = $request->attributes->get(KuleReadTool::ACTOR_ATTRIBUTE);
        $connection = $request->attributes->get(KuleReadTool::CONNECTION_ATTRIBUTE);

        if (! $actor instanceof User || ! is_string($connection)) {
            return false;
        }

        try {
            $authorize($actor, $connection, $this->permission);

            return true;
        } catch (HttpExceptionInterface) {
            return false;
        }
    }

    public function handle(Request $request, HttpRequest $http, AuthorizeToolCall $authorize): Response
    {
        $actor = $http->attributes->get(KuleReadTool::ACTOR_ATTRIBUTE);
        $connection = $http->attributes->get(KuleReadTool::CONNECTION_ATTRIBUTE);

        if (! $actor instanceof User || ! is_string($connection)) {
            return $this->failed('authentication_required');
        }

        try {
            $organization = $authorize($actor, $connection, $this->permission);
        } catch (HttpExceptionInterface $error) {
            return $this->failed(match ($error->getStatusCode()) {
                402 => 'payment_required',
                403 => 'permission_denied',
                429 => 'rate_limit_exceeded',
                default => 'operation_unavailable',
            });
        }

        $arguments = $request->validate($this->rules());
        $authorize->recordUse($actor, $connection);

        return Response::text($this->text($organization, $arguments));
    }

    /**
     * @return array<string, list<string>>
     */
    protected function rules(): array
    {
        return [];
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    abstract protected function text(Organization $organization, array $arguments): string;

    /**
     * @param  array<string, string>  $replacements
     */
    protected function render(string $template, Organization $organization, array $replacements = []): string
    {
        return strtr($template, [
            '{{context}}' => $this->context($organization),
            ...$replacements,
        ]);
    }

    protected function timezone(Organization $organization): string
    {
        return (new OrganizationPreferences($organization))->timezone();
    }

    protected function context(Organization $organization): string
    {
        $timezone = $this->timezone($organization);

        return 'Organization time zone: '.$timezone.'. Current date: '.now($timezone)->toDateString().'.';
    }

    private function failed(string $code): Response
    {
        return Response::error(json_encode(['error' => ['code' => $code]], JSON_THROW_ON_ERROR));
    }
}
