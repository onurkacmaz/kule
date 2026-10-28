<?php

namespace Features\Site\Home\Application;

use Features\Subscription\Infrastructure\Eloquent\Models\Plan;
use Features\Subscription\Shared\Enums\PlanInterval;
use Illuminate\Contracts\View\View;

/**
 * What Kule is and what it costs, for visitors of the API host and for
 * Paddle's website review of the domain the checkout runs on.
 */
class HomeController
{
    public function __invoke(): View
    {
        $plans = Plan::query()
            ->where('is_active', true)
            ->orderBy('price')
            ->get()
            ->map(fn (Plan $plan): array => ['name' => $plan->name, 'price' => $this->price($plan)]);

        return view('site::home', ['plans' => $plans]);
    }

    /**
     * E.g. "USD 29.00 per month, 14-day free trial".
     */
    private function price(Plan $plan): string
    {
        if ($plan->isFree()) {
            return 'Free forever';
        }

        $amount = $plan->currency.' '.number_format($plan->price / 100, 2);

        $price = match ($plan->interval) {
            PlanInterval::MONTHLY => "{$amount} per month",
            PlanInterval::YEARLY => "{$amount} per year",
            PlanInterval::LIFETIME => "{$amount} once",
        };

        return $plan->trial_days > 0 ? "{$price}, {$plan->trial_days}-day free trial" : $price;
    }
}
