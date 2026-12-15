<?php

namespace Features\Mcp\Auth\Http;

use App\Models\Organization;
use App\Models\User;
use Features\Mcp\Auth\Application\AuthorizeConsent;
use Features\Mcp\Auth\Application\OAuthLoginBridge;
use Features\Mcp\Auth\Infrastructure\OAuthTransaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final readonly class OAuthConsentController
{
    public function __construct(private AuthorizeConsent $consent, private OAuthLoginBridge $bridge) {}

    public function show(Request $request, string $transaction): JsonResponse
    {
        $record = OAuthTransaction::query()->findOrFail($transaction);
        $this->requirePending($record);
        /** @var User $actor */
        $actor = $request->user();

        $organizations = Organization::query()
            ->where(function ($query) use ($actor) {
                $query->where('owner_id', $actor->id)->orWhereHas('users', fn ($members) => $members->whereKey($actor->id));
            })
            ->orderBy('name')
            ->get()
            ->map(function (Organization $organization) use ($actor): ?array {
                try {
                    return [
                        'id' => $organization->id,
                        'name' => $organization->name,
                        'permissions' => $this->consent->permissions($actor, $organization),
                    ];
                } catch (HttpExceptionInterface $error) {
                    if (in_array($error->getStatusCode(), [402, 403], true)) {
                        return null;
                    }

                    throw $error;
                }
            })->filter()->values();

        return response()->json(['data' => [
            'client_name' => $record->client_name,
            'organizations' => $organizations,
        ]])->header('Cache-Control', 'no-store');
    }

    public function decide(Request $request, string $transaction): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:approve,deny'],
            'organization_id' => ['exclude_unless:decision,approve', 'required', 'uuid'],
            'permissions' => ['exclude_unless:decision,approve', 'required', 'array', 'list', 'max:64'],
            'permissions.*' => ['string', 'max:80', 'distinct:strict'],
        ]);
        /** @var User $actor */
        $actor = $request->user();

        $ticket = DB::transaction(function () use ($actor, $transaction, $data) {
            $record = OAuthTransaction::query()->lockForUpdate()->findOrFail($transaction);
            $this->requirePending($record);

            if ($data['decision'] === 'approve') {
                $organization = Organization::query()->findOrFail($data['organization_id']);
                abort_if(array_diff($data['permissions'], $this->consent->permissions($actor, $organization)) !== [], 403);
            }

            $ticket = $this->bridge->issue($actor, $record->id);
            abort_if($ticket === null, 409);
            $record->forceFill(['decision' => $data])->save();

            return $ticket;
        });

        return response()->json(['data' => [
            'ticket' => $ticket,
            'complete_url' => config('kule-mcp.origin').'/oauth/mcp/complete',
        ]])->header('Cache-Control', 'no-store');
    }

    private function requirePending(OAuthTransaction $transaction): void
    {
        abort_if($transaction->completed_at !== null || $transaction->decision !== null || $transaction->expires_at->lte(now()), 409);
    }
}
