<?php

use App\Models\Calendar;
use App\Models\Display;
use App\Models\EventSubscription;
use App\Models\GoogleAccount;
use App\Models\OutlookAccount;
use App\Models\Room;
use App\Models\User;
use App\Services\EventService;
use App\Services\GoogleService;
use App\Services\OutlookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/*
 * A webhook used to empty a display's event cache, which made the next tablet to poll fetch the
 * calendar inside its own request. It now refetches after the webhook's response instead, so
 * tablets keep being served from the cache.
 */

function graphEvent(string $id, string $subject): array
{
    $start = Carbon::now()->addHour();

    return [
        'id' => $id,
        'subject' => $subject,
        'body' => ['content' => ''],
        'bodyPreview' => '',
        'isAllDay' => false,
        'location' => ['displayName' => ''],
        'start' => ['dateTime' => $start->utc()->toIso8601String(), 'timeZone' => 'UTC'],
        'end' => ['dateTime' => $start->copy()->addHour()->utc()->toIso8601String(), 'timeZone' => 'UTC'],
        'onlineMeeting' => null,
        'onlineMeetingUrl' => null,
        'organizer' => ['emailAddress' => ['name' => 'Organizer']],
    ];
}

function runDeferred(): void
{
    app(DeferredCallbackCollection::class)->invoke();
}

beforeEach(function () {
    Http::preventStrayRequests();
    config(['services.events.cache_enabled' => true]);

    $user = User::factory()->create();
    $workspace = $user->primaryWorkspace();

    $this->outlookAccount = OutlookAccount::factory()->create(['user_id' => $user->id]);

    $calendar = Calendar::factory()->create([
        'user_id' => $user->id,
        'workspace_id' => $workspace->id,
        'calendar_id' => 'room@example.com',
        'outlook_account_id' => $this->outlookAccount->id,
    ]);

    $this->display = Display::factory()->create([
        'user_id' => $user->id,
        'workspace_id' => $workspace->id,
        'calendar_id' => $calendar->id,
        'status' => 'active',
    ]);

    Room::factory()->create([
        'user_id' => $user->id,
        'workspace_id' => $workspace->id,
        'calendar_id' => $calendar->id,
        'email_address' => 'room@example.com',
    ]);

    $this->subscription = EventSubscription::factory()
        ->outlook($this->outlookAccount)
        ->create(['display_id' => $this->display->id]);

    $this->cacheKey = $this->display->getEventsCacheKey();
    Cache::put($this->cacheKey, collect(['old']), now()->addMinutes(15));
});

function outlookNotification(string $subscriptionId): array
{
    return [
        'subscriptionId' => $subscriptionId,
        'resource' => 'users/room@example.com/events/abc',
        'resourceData' => ['id' => 'abc'],
    ];
}

it('refetches once after a burst of outlook notifications for the same room', function () {
    $outlook = Mockery::mock(OutlookService::class);
    $outlook->shouldReceive('fetchEventsByUser')->once()->andReturn([graphEvent('new-1', 'Moved meeting')]);
    $this->app->instance(OutlookService::class, $outlook);

    $id = $this->subscription->subscription_id;
    $this->postJson('/api/webhook/outlook', ['value' => [
        outlookNotification($id),
        outlookNotification($id),
        outlookNotification($id),
    ]])->assertOk();

    runDeferred(); // no-op if the request's terminate already ran it

    $cached = Cache::get($this->cacheKey);
    expect($cached)->toHaveCount(1)
        ->and($cached->first()->summary)->toBe('Moved meeting');
});

it('keeps the cached events in place until the refresh has fetched new ones', function () {
    $outlook = Mockery::mock(OutlookService::class);
    $outlook->shouldReceive('fetchEventsByUser')->once()->andReturn([graphEvent('new-1', 'Moved meeting')]);
    $this->app->instance(OutlookService::class, $outlook);

    app(EventService::class)->refreshAfterWebhook($this->display);

    // A tablet polling now is served what was there, not sent to the calendar.
    expect(Cache::get($this->cacheKey))->toEqual(collect(['old']));

    runDeferred();

    expect(Cache::get($this->cacheKey)->first()->summary)->toBe('Moved meeting');
});

it('refreshes again for a change that arrives while a refresh is running', function () {
    $calls = 0;
    $outlook = Mockery::mock(OutlookService::class);
    $outlook->shouldReceive('fetchEventsByUser')->twice()->andReturnUsing(function () use (&$calls) {
        $calls++;

        // A webhook lands while the first fetch is in flight.
        if ($calls === 1) {
            app(EventService::class)->refreshAfterWebhook($this->display);
        }

        return [graphEvent("event-{$calls}", "Version {$calls}")];
    });
    $this->app->instance(OutlookService::class, $outlook);
    $service = app(EventService::class);

    $service->refreshAfterWebhook($this->display);
    runDeferred(); // first refresh, which schedules a second one
    runDeferred(); // the second refresh

    expect(Cache::get($this->cacheKey)->first()->summary)->toBe('Version 2');
});

it('does nothing with event caching turned off', function () {
    config(['services.events.cache_enabled' => false]);

    $outlook = Mockery::mock(OutlookService::class);
    $outlook->shouldNotReceive('fetchEventsByUser');
    $this->app->instance(OutlookService::class, $outlook);

    app(EventService::class)->refreshAfterWebhook($this->display);
    runDeferred();

    expect(Cache::get($this->cacheKey))->toEqual(collect(['old']));
});

it('ignores the sync message google sends for a new channel', function () {
    $googleAccount = GoogleAccount::factory()->create();
    $subscription = EventSubscription::factory()
        ->google($googleAccount)
        ->create(['display_id' => $this->display->id]);

    $google = Mockery::mock(GoogleService::class);
    $google->shouldNotReceive('fetchEvents');
    $this->app->instance(GoogleService::class, $google);

    $this->withHeaders([
        'X-Goog-Channel-ID' => $subscription->subscription_id,
        'X-Goog-Resource-State' => 'sync',
    ])->post('/api/webhook/google')->assertOk();

    runDeferred();

    expect(Cache::get($this->cacheKey))->toEqual(collect(['old']))
        ->and(Cache::has($this->cacheKey.':refresh-pending'))->toBeFalse();
});

it('empties the cache instead of caching no meetings when the calendar cannot be read', function () {
    $outlook = Mockery::mock(OutlookService::class);
    $outlook->shouldReceive('fetchEventsByUser')->once()->andThrow(new Exception('Graph is down', 503));
    $this->app->instance(OutlookService::class, $outlook);

    app(EventService::class)->refreshAfterWebhook($this->display);
    runDeferred();

    // An empty list would read on the tablet as a free room; with nothing cached the next poll
    // asks the calendar itself.
    expect(Cache::has($this->cacheKey))->toBeFalse();
});

it('does not put back events fetched before a booking cleared the cache', function () {
    $service = null;
    $outlook = Mockery::mock(OutlookService::class);
    $outlook->shouldReceive('fetchEventsByUser')->once()->andReturnUsing(function () use (&$service) {
        // A booking or cancellation lands while the refresh is fetching, and clears the cache.
        $display = $this->display;
        (fn () => $this->clearEventsCache($display))->call($service);

        return [graphEvent('before-booking', 'Read before the booking')];
    });
    $this->app->instance(OutlookService::class, $outlook);
    $service = app(EventService::class);

    $service->refreshAfterWebhook($this->display);
    runDeferred();

    expect(Cache::has($this->cacheKey))->toBeFalse();
});
