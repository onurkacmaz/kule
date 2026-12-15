<?php

namespace Features\Mcp\Tools\Application;

use App\Models\User;
use Features\Mcp\Monitors\Application\ReadMonitors;
use Features\Mcp\Reports\Application\ReadReports;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final readonly class CallTool
{
    public function __construct(
        private ReadMonitors $monitors,
        private ReadReports $reports,
    ) {}

    /**
     * The protocol adapter resolves the actor and connection from its verified token.
     *
     * @param  array<string, mixed>  $arguments
     * @return array{data: array<string, mixed>}|array{error: array<string, mixed>}
     */
    public function __invoke(User $actor, string $connectionId, string $tool, array $arguments = []): array
    {
        try {
            return match ($tool) {
                'list_monitors' => ['data' => $this->monitors->list($actor, $connectionId, $arguments)],
                'get_monitor' => ['data' => $this->monitors->get($actor, $connectionId, $arguments)],
                'get_report_overview' => ['data' => $this->reports->overview($actor, $connectionId, $arguments)],
                'get_sla_report' => ['data' => $this->reports->sla($actor, $connectionId, $arguments)],
                default => $this->error('unknown_tool', 'This Kule tool is unavailable.'),
            };
        } catch (ValidationException $error) {
            return $this->error('validation_failed', 'One or more tool arguments are invalid.', [
                'fields' => array_keys($error->errors()),
            ]);
        } catch (ModelNotFoundException) {
            return $this->error('resource_not_found', 'The requested resource could not be found.');
        } catch (HttpExceptionInterface $error) {
            return match ($error->getStatusCode()) {
                402 => $this->error('payment_required', 'MCP requires an eligible paid subscription.'),
                403 => $this->error('permission_denied', 'This connection cannot use the tool.'),
                404 => $this->error('resource_not_found', 'The requested resource could not be found.'),
                409 => $this->error('operation_conflict', 'The operation conflicts with its current state.'),
                429 => $this->error('rate_limit_exceeded', 'Too many MCP tool calls.', [
                    'retry_after' => (int) ($error->getHeaders()['Retry-After'] ?? 0),
                ]),
                default => throw $error,
            };
        }
    }

    /** @return array{error: array<string,mixed>} */
    private function error(string $code, string $message, array $details = []): array
    {
        return ['error' => ['code' => $code, 'message' => $message, ...$details]];
    }
}
