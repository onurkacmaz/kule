<?php

use App\Models\User;
use Features\Mcp\Auth\Application\OAuthLoginBridge;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->bridge = app(OAuthLoginBridge::class);
    $this->user = User::factory()->create();
    $this->transactionId = (string) Str::uuid();
});

it('stores only a digest and resolves the intended user once', function (): void {
    $ticket = $this->bridge->issue($this->user, $this->transactionId);
    $stored = DB::table('mcp_oauth_login_tickets')->sole();

    expect($ticket)->toMatch('/\A[0-9a-f]{64}\z/')
        ->and($stored->ticket_hash)->toBe(hash('sha256', $ticket))->not->toBe($ticket)
        ->and($stored->transaction_hash)->toBe(hash('sha256', $this->transactionId))
        ->and($stored->user_id)->toBe($this->user->id)
        ->and($this->bridge->consume($this->transactionId, $ticket)?->is($this->user))->toBeTrue()
        ->and($this->bridge->consume($this->transactionId, $ticket))->toBeNull();
});

it('binds a ticket to its authorization transaction without spending it on a mismatch', function (): void {
    $ticket = $this->bridge->issue($this->user, $this->transactionId);
    $otherTransaction = (string) Str::uuid();

    expect($this->bridge->consume($otherTransaction, $ticket))->toBeNull()
        ->and($this->bridge->consume($this->transactionId, str_repeat('0', 64)))->toBeNull()
        ->and($this->bridge->consume($this->transactionId, $ticket)?->is($this->user))->toBeTrue();
});

it('does not issue twice for the same transaction or switch the attached user', function (): void {
    $ticket = $this->bridge->issue($this->user, $this->transactionId);
    $other = User::factory()->create();

    expect($this->bridge->issue($other, $this->transactionId))->toBeNull()
        ->and($this->bridge->consume($this->transactionId, $ticket)?->is($this->user))->toBeTrue()
        ->and($this->bridge->issue($other, $this->transactionId))->toBeNull();
});

it('allows only one claim when two consumers see the same available ticket', function (): void {
    $ticket = $this->bridge->issue($this->user, $this->transactionId);
    $interleaved = false;
    $secondConsumer = null;

    DB::listen(function (QueryExecuted $event) use ($ticket, &$interleaved, &$secondConsumer): void {
        if ($interleaved || ! str_starts_with($event->sql, 'select') || ! str_contains($event->sql, 'mcp_oauth_login_tickets')) {
            return;
        }

        // Pause the first caller after its read so the second can claim the row.
        $interleaved = true;
        $secondConsumer = (new OAuthLoginBridge)->consume($this->transactionId, $ticket);
    });

    expect($this->bridge->consume($this->transactionId, $ticket))->toBeNull()
        ->and($interleaved)->toBeTrue()
        ->and($secondConsumer?->is($this->user))->toBeTrue();
});

it('rejects an expired ticket and a ticket issued for a different purpose', function (): void {
    $this->freezeTime();

    $ticket = $this->bridge->issue($this->user, $this->transactionId);
    DB::table('mcp_oauth_login_tickets')->update(['purpose' => 'another-purpose']);
    expect($this->bridge->consume($this->transactionId, $ticket))->toBeNull();

    DB::table('mcp_oauth_login_tickets')->update(['purpose' => 'mcp-oauth-web-login']);
    $this->travel(60)->seconds();
    expect($this->bridge->consume($this->transactionId, $ticket))->toBeNull()
        ->and(DB::table('mcp_oauth_login_tickets')->value('consumed_at'))->toBeNull();
});

it('rejects malformed transaction identifiers and disabled identities', function (): void {
    expect($this->bridge->issue($this->user, 'invalid'))->toBeNull();

    $ticket = $this->bridge->issue($this->user, $this->transactionId);
    $this->user->delete();

    expect($this->bridge->issue($this->user, (string) Str::uuid()))->toBeNull()
        ->and($this->bridge->consume($this->transactionId, $ticket))->toBeNull();
});
