<?php

namespace Features\Subscription\Shared\Support;

use App\Models\Organization;
use Features\Subscription\Infrastructure\Paddle\PaddleBillable;
use Features\Subscription\Infrastructure\Polar\PolarApi;
use Features\Subscription\Infrastructure\Polar\PolarSubscription;
use Features\Subscription\Shared\Contracts\BillingSubscription;
use Generator;
use Laravel\Cashier\Cashier as Stripe;
use Laravel\Paddle\Cashier as Paddle;
use RuntimeException;

final readonly class SubscriptionPaymentHistory
{
    public function __construct(private PolarApi $polar) {}

    public function findPayment(Organization $organization, BillingSubscription $subscription): ?ProviderSubscriptionPayment
    {
        $subscriptionId = $subscription->providerId();
        $candidates = match ($subscription->provider()) {
            'stripe' => $this->stripeInvoices($subscriptionId, $organization->stripe_id),
            'paddle' => $this->paddleTransactions($subscriptionId, PaddleBillable::of($organization)->customer?->paddle_id),
            'polar' => $this->polarOrders($subscriptionId, $subscription instanceof PolarSubscription ? $subscription->polar_customer_id : null),
            default => [],
        };

        foreach ($candidates as $payment) {
            if ($payment?->subscriptionId === $subscriptionId) {
                return $payment;
            }
        }

        return null;
    }

    /** @return Generator<int, ProviderSubscriptionPayment|null> */
    private function stripeInvoices(string $subscriptionId, ?string $customerId): Generator
    {
        if ($customerId === null || $customerId === '') {
            return;
        }

        $stripe = Stripe::stripe();
        $invoices = $stripe->invoices->all([
            'customer' => $customerId,
            'subscription' => $subscriptionId,
            'status' => 'paid',
            'limit' => 100,
        ]);

        foreach ($invoices->autoPagingIterator() as $invoice) {
            if ($invoice->customer !== $customerId || $invoice->status !== 'paid'
                || ($invoice->paid_out_of_band ?? false) === true) {
                continue;
            }

            $candidate = ProviderSubscriptionPayment::stripe($invoice->toArray());

            if ($candidate?->subscriptionId !== $subscriptionId) {
                continue;
            }

            $payments = $stripe->invoicePayments->all(['invoice' => $candidate->paymentId, 'limit' => 100]);

            foreach ($payments->autoPagingIterator() as $payment) {
                // A paid invoice can also represent an out-of-band settlement.
                if ($payment->invoice === $candidate->paymentId && $payment->status === 'paid'
                    && in_array($payment->payment?->type, ['payment_intent', 'charge'], true)) {
                    yield ProviderSubscriptionPayment::stripe([
                        ...$invoice->toArray(),
                        'amount_paid' => $payment->amount_paid,
                    ]);
                }
            }
        }
    }

    /** @return Generator<int, ProviderSubscriptionPayment|null> */
    private function paddleTransactions(string $subscriptionId, ?string $customerId): Generator
    {
        if ($customerId === null || $customerId === '') {
            return;
        }

        $query = [
            'customer_id' => $customerId,
            'subscription_id' => $subscriptionId,
            'status' => 'completed',
            'per_page' => 100,
        ];
        $seenCursors = [];

        do {
            $response = Paddle::api('GET', 'transactions', $query)->throw();
            $transactions = $response->json('data');
            $pagination = $response->json('meta.pagination');

            if (! is_array($transactions) || ! is_bool($pagination['has_more'] ?? null)) {
                throw new RuntimeException('Invalid Paddle transaction page.');
            }

            foreach ($transactions as $transaction) {
                if (is_array($transaction) && ($transaction['customer_id'] ?? null) === $customerId) {
                    yield ProviderSubscriptionPayment::paddle($transaction);
                }
            }

            if ($pagination['has_more']) {
                // Keep the authenticated request on the configured Paddle host.
                $next = $pagination['next'] ?? null;
                parse_str(is_string($next) ? (string) parse_url($next, PHP_URL_QUERY) : '', $cursor);
                $after = $cursor['after'] ?? null;

                if (! is_string($after) || ! preg_match('/^txn_[a-z0-9]+$/D', $after)
                    || isset($seenCursors[$after])) {
                    throw new RuntimeException('Invalid Paddle transaction cursor.');
                }

                $seenCursors[$after] = true;
                $query['after'] = $after;
            }
        } while ($pagination['has_more']);
    }

    /** @return Generator<int, ProviderSubscriptionPayment|null> */
    private function polarOrders(string $subscriptionId, ?string $customerId): Generator
    {
        if ($customerId === null || $customerId === '') {
            return;
        }

        for ($page = 1; ; $page++) {
            $response = $this->polar->paidOrders($subscriptionId, $customerId, $page);
            $orders = $response['items'] ?? null;
            $maxPage = $response['pagination']['max_page'] ?? null;

            if (! is_array($orders) || ! is_int($maxPage)) {
                throw new RuntimeException('Invalid Polar order page.');
            }

            foreach ($orders as $order) {
                if (is_array($order) && ($order['customer_id'] ?? null) === $customerId
                    && ($order['status'] ?? null) === 'paid') {
                    yield ProviderSubscriptionPayment::polar($order);
                }
            }

            if ($page >= $maxPage) {
                return;
            }
        }
    }
}
