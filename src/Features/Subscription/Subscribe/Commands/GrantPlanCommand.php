<?php

namespace Features\Subscription\Subscribe\Commands;

use App\Models\Organization;
use DomainException;
use Features\Subscription\Infrastructure\Eloquent\Models\Plan;
use Features\Subscription\Subscribe\Application\GrantPlan;
use Illuminate\Console\Command;

class GrantPlanCommand extends Command
{
    protected $signature = 'subscriptions:grant-plan
        {organization : The organization\'s id}
        {plan : The plan\'s slug, e.g. pro-monthly or free}';

    protected $description = 'Put an organization on a plan by hand, without Stripe';

    public function handle(GrantPlan $grant): int
    {
        $organization = Organization::query()->find($this->argument('organization'));

        if (! $organization) {
            $this->error("No organization has the id {$this->argument('organization')}.");

            return self::FAILURE;
        }

        $plan = Plan::query()->where('slug', $this->argument('plan'))->where('is_active', true)->first();

        if (! $plan) {
            $slugs = Plan::query()->where('is_active', true)->orderBy('price')->pluck('slug')->implode(', ');
            $this->error("No active plan has the slug {$this->argument('plan')}. Active plans: {$slugs}.");

            return self::FAILURE;
        }

        try {
            $grant($organization, $plan);
        } catch (DomainException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("{$organization->name} ({$organization->id}) is now on {$plan->name}.");

        return self::SUCCESS;
    }
}
