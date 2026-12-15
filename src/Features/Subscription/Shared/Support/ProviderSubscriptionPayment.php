<?php

namespace Features\Subscription\Shared\Support;

final readonly class ProviderSubscriptionPayment
{
    private function __construct(
        public string $subscriptionId,
        public string $paymentId,
        public int $amount,
    ) {}

    public static function stripe(array $invoice): ?self
    {
        if (! in_array($invoice['billing_reason'] ?? null, [
            'subscription', 'subscription_create', 'subscription_cycle', 'subscription_update',
        ], true)) {
            return null;
        }

        return self::from(
            $invoice['parent']['subscription_details']['subscription'] ?? $invoice['subscription'] ?? null,
            $invoice['id'] ?? null,
            $invoice['amount_paid'] ?? null,
        );
    }

    public static function paddle(array $transaction): ?self
    {
        if (($transaction['status'] ?? null) !== 'completed' || in_array($transaction['origin'] ?? null, [
            'subscription_charge', 'subscription_payment_method_change',
        ], true)) {
            return null;
        }

        return self::from(
            $transaction['subscription_id'] ?? null,
            $transaction['id'] ?? null,
            $transaction['details']['totals']['grand_total'] ?? null,
        );
    }

    public static function polar(array $order): ?self
    {
        if (($order['paid'] ?? false) !== true || ! in_array($order['billing_reason'] ?? null, [
            'subscription_create', 'subscription_cycle', 'subscription_update',
        ], true)) {
            return null;
        }

        return self::from($order['subscription_id'] ?? null, $order['id'] ?? null, $order['due_amount'] ?? null);
    }

    private static function from(mixed $subscriptionId, mixed $paymentId, mixed $amount): ?self
    {
        if (! is_string($subscriptionId) || $subscriptionId === ''
            || ! is_string($paymentId) || $paymentId === ''
            || (! is_int($amount) && ! is_string($amount))) {
            return null;
        }

        $amount = filter_var($amount, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $amount === false ? null : new self($subscriptionId, $paymentId, $amount);
    }
}
