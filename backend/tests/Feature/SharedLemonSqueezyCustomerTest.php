<?php

use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'settings.is_self_hosted' => false,
        'lemon-squeezy.signing_secret' => 'test-secret',
    ]);
});

/**
 * Lemon Squeezy keeps one customer per e-mail address per store, while billing lives on the
 * workspace. One person paying for a second workspace, or still carrying a user-addressed
 * customer row from before billing moved, therefore arrives with a customer id that is
 * already on another billable. The vendor webhook inserts a customer row for the new
 * billable before it writes anything else, so that insert must not be refused.
 */

/**
 * A webhook payload as Lemon Squeezy sends it for a checkout started on $workspace.
 */
function sharedCustomerPayload(string $event, Workspace $workspace, string $id, string $customerId): array
{
    $attributes = [
        'customer_id' => (int) $customerId,
        'status' => $event === 'order_created' ? 'paid' : 'on_trial',
        'product_id' => 1275684,
        'variant_id' => 1994412,
        'card_brand' => 'amex',
        'card_last_four' => '1003',
        'trial_ends_at' => now()->addDays(14)->toIso8601String(),
        'renews_at' => now()->addDays(14)->toIso8601String(),
        'ends_at' => null,
        'identifier' => 'order-identifier',
        'order_number' => 1,
        'currency' => 'USD',
        'subtotal' => 0,
        'discount_total' => 0,
        'tax' => 0,
        'total' => 0,
        'tax_name' => 'VAT',
        'refunded' => false,
        'refunded_at' => null,
        'created_at' => now()->toIso8601String(),
        'first_order_item' => ['product_id' => 1275684, 'variant_id' => 1994412],
    ];

    return [
        'meta' => [
            'event_name' => $event,
            'custom_data' => [
                'billable_id' => (string) $workspace->id,
                'billable_type' => $workspace->getMorphClass(),
                'subscription_type' => 'default',
            ],
        ],
        'data' => ['id' => $id, 'attributes' => $attributes],
    ];
}

/**
 * Post a webhook signed the way Lemon Squeezy signs it, over the exact JSON body.
 */
function postSignedWebhook($test, array $payload)
{
    $signature = hash_hmac('sha256', json_encode($payload), config('lemon-squeezy.signing_secret'));

    return $test->postJson('/lemon-squeezy/webhook', $payload, ['X-Signature' => $signature]);
}

it('activates Pro on a workspace whose Lemon Squeezy customer already backs another billable', function (string $existingBillable) {
    $existing = $existingBillable === 'user' ? User::factory()->create() : Workspace::factory()->create();

    DB::table('lemon_squeezy_customers')->insert([
        'billable_id' => $existing->id,
        'billable_type' => $existing->getMorphClass(),
        'lemon_squeezy_id' => '3033147',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $workspace = Workspace::factory()->create();

    postSignedWebhook($this, sharedCustomerPayload('order_created', $workspace, '10189246', '3033147'))
        ->assertOk();
    postSignedWebhook($this, sharedCustomerPayload('subscription_created', $workspace, '2720450', '3033147'))
        ->assertOk();

    $workspace->refresh();

    expect($workspace->hasPro())->toBeTrue()
        ->and($workspace->subscriptions()->count())->toBe(1)
        ->and($workspace->customer->lemon_squeezy_id)->toBe('3033147')
        ->and($workspace->hasBillingPortal())->toBeTrue();

    // The billable that had the customer first keeps it.
    expect(DB::table('lemon_squeezy_customers')
        ->where('billable_id', $existing->id)
        ->value('lemon_squeezy_id'))->toBe('3033147');
})->with(['user', 'workspace']);
