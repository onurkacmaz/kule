<?php

namespace Features\Mcp\Auth\Application;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class OAuthLoginBridge
{
    private const string PURPOSE = 'mcp-oauth-web-login';

    private const int TTL_SECONDS = 60;

    /**
     * Issue after a server-authenticated Sanctum request. The transaction ID
     * must refer to a server-side OAuth transaction bound to the initiating
     * browser. The browser's OAuth state parameter cannot supply that binding.
     */
    public function issue(User $user, #[\SensitiveParameter] string $transactionId): ?string
    {
        if (! $this->validTransactionId($transactionId) || $user->trashed()
            || ! User::query()->whereKey($user->getKey())->exists()) {
            return null;
        }

        $ticket = bin2hex(random_bytes(32));
        $issued = DB::table('mcp_oauth_login_tickets')->insertOrIgnore([
            'ticket_hash' => hash('sha256', $ticket),
            'purpose' => self::PURPOSE,
            'transaction_hash' => hash('sha256', $transactionId),
            'user_id' => $user->getKey(),
            'expires_at' => now()->addSeconds(self::TTL_SECONDS),
        ]);

        return $issued === 1 ? $ticket : null;
    }

    /**
     * Resolve the original user once. The web caller must verify the same
     * browser transaction before consuming the ticket and regenerate the
     * session ID when establishing the authenticated session.
     */
    public function consume(#[\SensitiveParameter] string $transactionId, #[\SensitiveParameter] string $ticket): ?User
    {
        if (! $this->validTransactionId($transactionId) || ! preg_match('/\A[0-9a-f]{64}\z/', $ticket)) {
            return null;
        }

        $userId = $this->availableTicket($transactionId, $ticket)->value('user_id');
        if (! is_string($userId)) {
            return null;
        }

        // The conditional write is the claim. Multiple workers may see the
        // same candidate, but only one can mark it consumed.
        $claimed = $this->availableTicket($transactionId, $ticket)
            ->where('user_id', $userId)
            ->update(['consumed_at' => now()]);

        return $claimed === 1 ? User::query()->find($userId) : null;
    }

    private function availableTicket(
        #[\SensitiveParameter] string $transactionId,
        #[\SensitiveParameter] string $ticket
    ): Builder {
        return DB::table('mcp_oauth_login_tickets')
            ->where('purpose', self::PURPOSE)
            ->where('transaction_hash', hash('sha256', $transactionId))
            ->where('ticket_hash', hash('sha256', $ticket))
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now());
    }

    private function validTransactionId(#[\SensitiveParameter] string $transactionId): bool
    {
        return preg_match('/\A[A-Za-z0-9_-]{32,128}\z/', $transactionId) === 1;
    }
}
