<?php

use App\Enums\AccountStatus;
use App\Models\Calendar;
use App\Models\Display;
use App\Models\EventSubscription;
use App\Models\GoogleAccount;
use App\Models\OutlookAccount;
use App\Services\GoogleService;
use App\Services\OutlookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/*
 * Outlook subscriptions live six hours. They used to live three hours and be deleted and created again
 * once expired, leaving a gap without webhooks each time. Now a live one is extended with a PATCH in its last
 * hour, keeping its ID; only an expired or unknown one is replaced.
 */

beforeEach(function () {
    Http::preventStrayRequests();
});

function renewalOutlookDisplay(): array
{
    $account = OutlookAccount::factory()->create(['status' => AccountStatus::CONNECTED]);
    $calendar = Calendar::factory()->create([
        'outlook_account_id' => $account->id,
        'calendar_id' => 'calendar-id',
    ]);
    $display = Display::factory()->create(['calendar_id' => $calendar->id, 'status' => 'active']);

    return [$account, $display];
}

function renewalFakeGraph(int $patchStatus = 200): void
{
    Http::fake(function (Request $request) use ($patchStatus) {
        return match ($request->method()) {
            'PATCH' => $patchStatus === 200
                ? Http::response(['expirationDateTime' => $request['expirationDateTime']])
                : Http::response(['error' => ['message' => 'nope']], $patchStatus),
            'POST' => Http::response([
                'id' => 'new-subscription',
                'resource' => '/me/calendars/calendar-id/events',
                'expirationDateTime' => $request['expirationDateTime'],
                'notificationUrl' => 'https://example.com/webhook',
            ]),
            'DELETE' => Http::response(null, 204),
        };
    });
}

function renewalGraphCalls(string $method): int
{
    return Http::recorded(fn (Request $request) => $request->method() === $method)->count();
}

it('extends an outlook subscription in its last hour, keeping its id', function () {
    renewalFakeGraph();
    [$account, $display] = renewalOutlookDisplay();
    $subscription = EventSubscription::factory()->outlook($account)->create([
        'display_id' => $display->id,
        'subscription_id' => 'existing',
        'expiration' => now()->addMinutes(30),
    ]);

    $this->artisan('app:renew-subscriptions')->assertExitCode(0);

    expect(renewalGraphCalls('PATCH'))->toBe(1)
        ->and(renewalGraphCalls('POST'))->toBe(0)
        ->and(renewalGraphCalls('DELETE'))->toBe(0);

    $subscription->refresh();
    expect($subscription->subscription_id)->toBe('existing')
        ->and(Carbon::parse($subscription->expiration)->isAfter(now()->addHours(5)->addMinutes(55)))->toBeTrue()
        ->and(Carbon::parse($subscription->expiration)->isBefore(now()->addHours(6)->addMinute()))->toBeTrue();

    Http::assertSent(fn (Request $request) => $request->method() === 'PATCH'
        && str_ends_with($request->url(), '/subscriptions/existing'));
});

it('leaves an outlook subscription alone while it has more than an hour left', function () {
    renewalFakeGraph();
    [$account, $display] = renewalOutlookDisplay();
    EventSubscription::factory()->outlook($account)->create([
        'display_id' => $display->id,
        'expiration' => now()->addHours(2),
    ]);

    $this->artisan('app:renew-subscriptions')->assertExitCode(0);

    Http::assertNothingSent();
});

it('keeps a live outlook subscription when graph has a passing failure', function () {
    renewalFakeGraph(patchStatus: 503);
    [$account, $display] = renewalOutlookDisplay();
    EventSubscription::factory()->outlook($account)->create([
        'display_id' => $display->id,
        'subscription_id' => 'existing',
        'expiration' => now()->addMinutes(30),
    ]);

    $this->artisan('app:renew-subscriptions')->assertExitCode(0);

    expect(renewalGraphCalls('PATCH'))->toBe(1)
        ->and(renewalGraphCalls('POST'))->toBe(0)
        ->and(renewalGraphCalls('DELETE'))->toBe(0);
    expect($display->eventSubscriptions()->pluck('subscription_id')->all())->toBe(['existing']);
});

it('replaces an outlook subscription that graph no longer knows', function () {
    renewalFakeGraph(patchStatus: 404);
    [$account, $display] = renewalOutlookDisplay();
    EventSubscription::factory()->outlook($account)->create([
        'display_id' => $display->id,
        'subscription_id' => 'unknown-to-graph',
        'expiration' => now()->addMinutes(30),
    ]);

    $this->artisan('app:renew-subscriptions')->assertExitCode(0);

    expect(renewalGraphCalls('PATCH'))->toBe(1)
        ->and(renewalGraphCalls('POST'))->toBe(1);
    expect($display->eventSubscriptions()->pluck('subscription_id')->all())->toBe(['new-subscription']);
});

it('replaces an outlook subscription that has already expired, without a patch', function () {
    renewalFakeGraph();
    [$account, $display] = renewalOutlookDisplay();
    EventSubscription::factory()->outlook($account)->create([
        'display_id' => $display->id,
        'subscription_id' => 'gone',
        'expiration' => now()->subMinute(),
    ]);

    $this->artisan('app:renew-subscriptions')->assertExitCode(0);

    expect(renewalGraphCalls('PATCH'))->toBe(0)
        ->and(renewalGraphCalls('POST'))->toBe(1);
    expect($display->eventSubscriptions()->pluck('subscription_id')->all())->toBe(['new-subscription']);
});

it('creates outlook subscriptions for six hours', function () {
    renewalFakeGraph();
    [$account, $display] = renewalOutlookDisplay();

    $subscription = app(OutlookService::class)->createEventSubscriptionByCalendar($account, $display, 'calendar-id');

    expect(Carbon::parse($subscription->expiration)->isBefore(now()->addHours(6)->addMinute()))->toBeTrue()
        ->and(Carbon::parse($subscription->expiration)->isAfter(now()->addHours(5)->addMinutes(55)))->toBeTrue();
});

it('does not touch a google channel before it has expired', function () {
    $account = GoogleAccount::factory()->create(['status' => AccountStatus::CONNECTED]);
    $calendar = Calendar::factory()->create([
        'google_account_id' => $account->id,
        'calendar_id' => 'someone@example.com',
    ]);
    $display = Display::factory()->create(['calendar_id' => $calendar->id]);
    EventSubscription::factory()->google($account)->create([
        'display_id' => $display->id,
        'expiration' => now()->addMinutes(30),
    ]);

    $google = mock(GoogleService::class);
    $google->shouldNotReceive('createEventSubscription');
    $google->shouldNotReceive('deleteEventSubscription');
    app()->instance(GoogleService::class, $google);

    $this->artisan('app:renew-subscriptions')->assertExitCode(0);
});
