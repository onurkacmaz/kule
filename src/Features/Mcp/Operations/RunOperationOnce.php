<?php

namespace Features\Mcp\Operations;

use App\Models\User;
use Closure;
use Features\Mcp\Infrastructure\Eloquent\McpConnection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class RunOperationOnce
{
    public function __construct(private ExecuteOperation $execute) {}

    /**
     * @param  Closure(): array  $perform
     */
    public function __invoke(User $actor, string $connectionId, string $name, array $operation, array $arguments, mixed $key, Closure $perform): array
    {
        abort_unless(is_string($key) && Str::isUuid($key), 422);
        $fingerprint = hash_hmac('sha256', json_encode([$name, $this->canonical($arguments)], JSON_THROW_ON_ERROR), config('app.key'));

        return DB::transaction(function () use ($actor, $connectionId, $fingerprint, $key, $operation, $perform) {
            $connection = McpConnection::query()->where('user_id', $actor->id)->lockForUpdate()->findOrFail($connectionId);
            abort_if($connection->revoked_at !== null || ! in_array($operation['scope'], $connection->permissions, true), 403);
            $this->execute->authorize($actor, $connectionId, $operation);

            $entry = DB::table('mcp_idempotency_keys')->where(['connection_id' => $connectionId, 'request_key' => $key]);
            $entry->where('expires_at', '<=', now())->delete();
            $existing = DB::table('mcp_idempotency_keys')->where(['connection_id' => $connectionId, 'request_key' => $key])->first();
            if ($existing) {
                abort_unless(hash_equals($existing->fingerprint, $fingerprint), 409);

                return json_decode(Crypt::decryptString($existing->response), true, flags: JSON_THROW_ON_ERROR);
            }

            $result = $perform();
            DB::table('mcp_idempotency_keys')->insert([
                'connection_id' => $connectionId,
                'request_key' => $key,
                'fingerprint' => $fingerprint,
                'response' => Crypt::encryptString(json_encode($result, JSON_THROW_ON_ERROR)),
                'expires_at' => now()->addDay(),
            ]);

            return $result;
        });
    }

    private function canonical(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn ($item) => is_array($item) ? $this->canonical($item) : $item, $value);
    }
}
