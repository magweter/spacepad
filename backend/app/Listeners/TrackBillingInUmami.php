<?php

namespace App\Listeners;

use App\Models\Workspace;
use App\Services\Analytics\Umami;
use LemonSqueezy\Laravel\Events\SubscriptionCancelled;
use LemonSqueezy\Laravel\Events\SubscriptionExpired;
use LemonSqueezy\Laravel\Events\SubscriptionPaymentFailed;
use LemonSqueezy\Laravel\Events\SubscriptionPaymentSuccess;
use LemonSqueezy\Laravel\Events\SubscriptionResumed;

/**
 * What happens to a subscription after checkout, from the Lemon Squeezy webhooks.
 *
 * Every successful payment carries its amount, so Umami's revenue report shows what each
 * source and campaign actually brought in, renewals included.
 */
class TrackBillingInUmami
{
    public function handlePayment(SubscriptionPaymentSuccess $event): void
    {
        $attributes = $event->payload['data']['attributes'] ?? [];

        $this->track($event->billable, 'payment', [
            'revenue' => isset($attributes['total']) ? round($attributes['total'] / 100, 2) : null,
            'currency' => isset($attributes['currency']) ? strtoupper((string) $attributes['currency']) : null,
            'billing_reason' => $attributes['billing_reason'] ?? null,
        ]);
    }

    public function handlePaymentFailed(SubscriptionPaymentFailed $event): void
    {
        $this->track($event->billable, 'payment_failed');
    }

    public function handleCancelled(SubscriptionCancelled $event): void
    {
        $this->track($event->subscription->fresh()?->billable ?? $event->billable, 'subscription_cancelled');
    }

    public function handleResumed(SubscriptionResumed $event): void
    {
        $this->track($event->billable, 'subscription_resumed');
    }

    public function handleExpired(SubscriptionExpired $event): void
    {
        $this->track($event->billable, 'subscription_expired');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function track(mixed $billable, string $name, array $data = []): void
    {
        if ($billable instanceof Workspace) {
            Umami::event($name, array_filter($data, fn ($value) => $value !== null), $billable, $billable->billingOwner());
        }
    }
}
