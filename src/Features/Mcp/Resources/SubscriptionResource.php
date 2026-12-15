<?php

namespace Features\Mcp\Resources;

use App\Models\Organization;
use App\Models\User;
use Laravel\Mcp\Request;

final class SubscriptionResource extends KuleResource
{
    protected string $name = 'subscription';

    protected string $title = 'Subscription';

    protected string $description = 'The organization subscription status, plan, quotas and limits. Payment credentials and provider session details are omitted.';

    protected string $uri = 'kule://subscription';

    protected ?string $permission = 'billing.read';

    protected function data(Organization $organization, User $actor, string $connectionId, Request $request): array
    {
        $subscription = $this->operation('get_subscription', $organization, $actor);
        $limits = $this->operation('get_subscription_limits', $organization, $actor);

        return [
            'subscription' => is_array($subscription['data'] ?? null) ? $subscription['data'] : [],
            'limits' => is_array($limits['data'] ?? null) ? $limits['data'] : [],
        ];
    }
}
