<?php

use App\Enums\EventSource;
use App\Enums\EventStatus;
use App\Enums\PermissionType;
use App\Models\Calendar;
use App\Models\Display;
use App\Models\Event;
use App\Models\GoogleAccount;
use App\Models\User;
use App\Services\EventService;
use App\Services\GoogleService;
use Google\Service\Calendar\Event as GoogleEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

afterEach(function () {
    Carbon::setTestNow();
});

/*
 * Booking and cancelling on a Google calendar used to poll Google until the change showed up
 * (up to five tries with 0.5 to 4 s pauses), all inside the tablet's request. A new booking is
 * shown from its DB row anyway, and a cancelled event Google still lists is now hidden instead.
 */

function googleEvent(string $id, Carbon $start, string $summary = 'Meeting'): GoogleEvent
{
    return new GoogleEvent([
        'id' => $id,
        'summary' => $summary,
        'status' => 'confirmed',
        'start' => ['dateTime' => $start->toRfc3339String()],
        'end' => ['dateTime' => $start->copy()->addHour()->toRfc3339String()],
    ]);
}

beforeEach(function () {
    // Mid-day, so events a few minutes ahead stay on the server's day the display is clamped to.
    Carbon::setTestNow(Carbon::today()->setTime(12, 0));

    config(['services.events.cache_enabled' => true]);

    $this->user = User::factory()->create();
    $workspace = $this->user->primaryWorkspace();

    $account = GoogleAccount::factory()->create([
        'user_id' => $this->user->id,
        'permission_type' => PermissionType::WRITE,
    ]);
    $calendar = Calendar::factory()->create([
        'user_id' => $this->user->id,
        'workspace_id' => $workspace->id,
        'google_account_id' => $account->id,
        'calendar_id' => 'team@example.com',
    ]);
    $this->display = Display::factory()->create([
        'user_id' => $this->user->id,
        'workspace_id' => $workspace->id,
        'calendar_id' => $calendar->id,
        'status' => 'active',
    ]);
    $this->calendar = $calendar;
});

it('books on google without asking google whether the booking shows up yet', function () {
    $created = false;
    $readsAfterBooking = 0;

    $google = Mockery::mock(GoogleService::class);
    $google->shouldReceive('createEvent')->once()->andReturnUsing(function () use (&$created) {
        $created = true;

        return googleEvent('g-new', now()->addMinutes(5));
    });
    // Whatever runs before the booking (the conflict check) may read the calendar; nothing after.
    $google->shouldReceive('fetchEvents')->andReturnUsing(function () use (&$created, &$readsAfterBooking) {
        $readsAfterBooking += $created ? 1 : 0;

        return [];
    });
    $this->app->instance(GoogleService::class, $google);

    $event = app(EventService::class)->bookRoom($this->display->id, $this->user->id, 'Quick meeting', 30);

    expect($event->external_id)->toBe('g-new')
        ->and($readsAfterBooking)->toBe(0);
});

it('shows a new booking google does not list yet', function () {
    $google = Mockery::mock(GoogleService::class);
    $google->shouldReceive('createEvent')->andReturn(googleEvent('g-new', now()->addMinutes(5)));
    $google->shouldReceive('fetchEvents')->andReturn([]);
    $this->app->instance(GoogleService::class, $google);

    $service = app(EventService::class);
    $booking = $service->bookRoom($this->display->id, $this->user->id, 'Quick meeting', 30);

    expect($service->getEventsForDisplay($this->display->id)->pluck('id'))->toContain($booking->id);
});

it('hides a cancelled tablet booking that google still lists', function () {
    $start = now()->addMinutes(10);
    $booking = Event::create([
        'display_id' => $this->display->id,
        'user_id' => $this->user->id,
        'calendar_id' => $this->calendar->id,
        'external_id' => 'g-booked',
        'source' => EventSource::GOOGLE,
        'status' => EventStatus::CONFIRMED,
        'summary' => 'Booked via tablet',
        'start' => $start,
        'end' => $start->copy()->addHour(),
        'timezone' => 'UTC',
    ]);

    $google = Mockery::mock(GoogleService::class);
    $google->shouldReceive('deleteEvent')->once();
    // Google is slow to forget it: it keeps coming back.
    $google->shouldReceive('fetchEvents')->andReturn([googleEvent('g-booked', $start, 'Booked via tablet')]);
    $this->app->instance(GoogleService::class, $google);

    $service = app(EventService::class);
    $service->cancelEvent($booking->id, $this->display->id);

    expect($booking->fresh()->status)->toBe(EventStatus::CANCELLED->value)
        ->and($service->getEventsForDisplay($this->display->id))->toBeEmpty();
});

it('hides a cancelled external event that google still lists', function () {
    $start = now()->addMinutes(10);

    $google = Mockery::mock(GoogleService::class);
    $google->shouldReceive('deleteEvent')->once();
    $google->shouldReceive('fetchEvents')->andReturn([googleEvent('g-external', $start)]);
    $this->app->instance(GoogleService::class, $google);

    $service = app(EventService::class);
    expect($service->getEventsForDisplay($this->display->id))->toHaveCount(1);

    $service->cancelEvent('g-external', $this->display->id);

    expect($service->getEventsForDisplay($this->display->id))->toBeEmpty();
});
