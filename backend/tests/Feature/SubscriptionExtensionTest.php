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
 * Outlook subscriptions used to live three hours and be deleted and created again once expired,
 * leaving a gap without webhooks each time. They now live about a week and are extended in place.
 * Google channels cannot be extended, so they are replaced a few hours early instead.
 */

beforeEach(function () {
    Http::preventStrayRequests();
});

function outlookDisplay(): array
{
    $account = OutlookAccount::factory()->create(['status' => AccountStatus::CONNECTED]);
    $calendar = Calendar::factory()->create([
        'outlook_account_id' => $account->id,
        'calendar_id' => 'calendar-id',
    ]);
    $display = Display::factory()->create(['calendar_id' => $calendar->id, 'status' => 'active']);

    return [$account, $display];
}

function fakeGraph(int $patchStatus = 200): void
{
    Http::fake(function (Request $request) use ($patchStatus) {
        return match ($request->method()) {
            'PATCH' => $patchStatus === 200
                ? Http::response(['expirationDateTime' => $request['expirationDateTime']])
                : Http::response(['error' => ['message' => 'not found']], $patchStatus),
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

function graphCalls(string $method): int
{
    return Http::recorded(fn (Request $request) => $request->method() === $method)->count();
}

it('extends an outlook subscription with less than a day left, keeping its id', function () {
    fakeGraph();
    [$account, $display] = outlookDisplay();
    $subscription = EventSubscription::factory()->outlook($account)->create([
        'display_id' => $display->id,
        'subscription_id' => 'existing',
        'expiration' => now()->addHours(2),
    ]);

    $this->artisan('app:renew-subscriptions')->assertExitCode(0);

    expect(graphCalls('PATCH'))->toBe(1)
        ->and(graphCalls('POST'))->toBe(0)
        ->and(graphCalls('DELETE'))->toBe(0);

    $subscription->refresh();
    expect($subscription->subscription_id)->toBe('existing')
        ->and(Carbon::parse($subscription->expiration)->isAfter(now()->addDays(6)))->toBeTrue();

    Http::assertSent(fn (Request $request) => $request->method() === 'PATCH'
        && str_ends_with($request->url(), '/subscriptions/existing'));
});

it('leaves an outlook subscription alone while it has more than a day left', function () {
    fakeGraph();
    [$account, $display] = outlookDisplay();
    EventSubscription::factory()->outlook($account)->create([
        'display_id' => $display->id,
        'expiration' => now()->addDays(3),
    ]);

    $this->artisan('app:renew-subscriptions')->assertExitCode(0);

    Http::assertNothingSent();
});

it('creates a new outlook subscription when the old one has already expired', function () {
    fakeGraph();
    [$account, $display] = outlookDisplay();
    EventSubscription::factory()->outlook($account)->create([
        'display_id' => $display->id,
        'subscription_id' => 'gone',
        'expiration' => now()->subMinute(),
    ]);

    $this->artisan('app:renew-subscriptions')->assertExitCode(0);

    expect(graphCalls('PATCH'))->toBe(0)
        ->and(graphCalls('POST'))->toBe(1);
    expect($display->eventSubscriptions()->pluck('subscription_id')->all())->toBe(['new-subscription']);
});

it('falls back to a new outlook subscription when graph will not extend it', function () {
    fakeGraph(patchStatus: 404);
    [$account, $display] = outlookDisplay();
    EventSubscription::factory()->outlook($account)->create([
        'display_id' => $display->id,
        'subscription_id' => 'unknown-to-graph',
        'expiration' => now()->addHours(2),
    ]);

    $this->artisan('app:renew-subscriptions')->assertExitCode(0);

    expect(graphCalls('PATCH'))->toBe(1)
        ->and(graphCalls('POST'))->toBe(1);
    expect($display->eventSubscriptions()->pluck('subscription_id')->all())->toBe(['new-subscription']);
});

it('asks graph for a subscription of about a week', function () {
    fakeGraph();
    [$account, $display] = outlookDisplay();

    $subscription = app(OutlookService::class)->createEventSubscriptionByCalendar($account, $display, 'calendar-id');

    expect(Carbon::parse($subscription->expiration)->isAfter(now()->addDays(6)))->toBeTrue()
        ->and(Carbon::parse($subscription->expiration)->isBefore(now()->addMinutes(10_080)))->toBeTrue();
});

function googleDisplay(): array
{
    $account = GoogleAccount::factory()->create(['status' => AccountStatus::CONNECTED]);
    $calendar = Calendar::factory()->create([
        'google_account_id' => $account->id,
        'calendar_id' => 'someone@example.com',
    ]);
    $display = Display::factory()->create(['calendar_id' => $calendar->id]);

    return [$account, $display];
}

it('opens a new google channel before the old one runs out, then drops the old one', function () {
    [$account, $display] = googleDisplay();
    $old = EventSubscription::factory()->google($account)->create([
        'display_id' => $display->id,
        'expiration' => now()->addHours(2),
    ]);

    $google = mock(GoogleService::class);
    $google->shouldReceive('createEventSubscription')->once()->ordered()
        ->andReturn(EventSubscription::factory()->google($account)->create(['display_id' => $display->id]));
    $google->shouldReceive('deleteEventSubscription')->once()->ordered()
        ->with(Mockery::on(fn ($sub) => $sub->id === $old->id));
    app()->instance(GoogleService::class, $google);

    $this->artisan('app:renew-subscriptions')->assertExitCode(0);
});

it('keeps the old google channel when opening a new one fails, and waits before trying again', function () {
    [$account, $display] = googleDisplay();
    EventSubscription::factory()->google($account)->create([
        'display_id' => $display->id,
        'expiration' => now()->addHours(2),
    ]);

    $google = mock(GoogleService::class);
    $google->shouldReceive('createEventSubscription')->once()->andReturnNull();
    $google->shouldNotReceive('deleteEventSubscription');
    app()->instance(GoogleService::class, $google);

    $this->artisan('app:renew-subscriptions')->assertExitCode(0);
    $this->artisan('app:renew-subscriptions')->assertExitCode(0);

    expect($display->eventSubscriptions()->count())->toBe(1);
});

it('leaves a google channel alone while it has hours to go', function () {
    [$account, $display] = googleDisplay();
    EventSubscription::factory()->google($account)->create([
        'display_id' => $display->id,
        'expiration' => now()->addHours(12),
    ]);

    $google = mock(GoogleService::class);
    $google->shouldNotReceive('createEventSubscription');
    $google->shouldNotReceive('deleteEventSubscription');
    app()->instance(GoogleService::class, $google);

    $this->artisan('app:renew-subscriptions')->assertExitCode(0);
});
