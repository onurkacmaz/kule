<?php

namespace Features\Mcp\Operations;

use App\Models\User;
use Closure;
use Features\Mcp\Infrastructure\Eloquent\McpConnection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class RecordToolCall
{
    /**
     * @param  Closure(): array  $call
     */
    public function __invoke(User $actor, string $connectionId, string $tool, Closure $call): array
    {
        $start = hrtime(true);
        $outcome = 'failed';
        try {
            $result = $call();
            $outcome = isset($result['error']) ? 'failed' : ($result['status'] ?? 'completed');

            return $result;
        } catch (HttpExceptionInterface $error) {
            $outcome = match ($error->getStatusCode()) {
                402, 403 => 'denied',
                429 => 'rate_limited',
                default => 'failed',
            };

            throw $error;
        } finally {
            rescue(function () use ($actor, $connectionId, $tool, $outcome, $start): void {
                if (! McpConnection::query()->where('user_id', $actor->id)->whereKey($connectionId)->exists()) {
                    return;
                }

                DB::table('mcp_tool_calls')->insert([
                    'connection_id' => $connectionId,
                    'tool' => $tool,
                    'outcome' => $outcome,
                    'duration_ms' => (int) ((hrtime(true) - $start) / 1000000),
                    'created_at' => now(),
                ]);
            }, report: false);
        }
    }
}
