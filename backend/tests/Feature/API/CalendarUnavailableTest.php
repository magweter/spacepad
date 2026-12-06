<?php

use App\Data\PermissionResult;
use App\Exceptions\CalendarUnavailable;
use App\Models\Calendar;
use App\Models\Device;
use App\Models\Display;
use App\Models\EventSubscription;
use App\Models\GoogleAccount;
use App\Models\OutlookAccount;
use App\Models\Room;
use App\Models\User;
use App\Services\DisplayService;
use App\Services\EventService;
use App\Services\GoogleService;
use App\Services\OutlookService;
use Google\Service\Calendar\Event;
use Google\Service\Calendar\EventDateTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

/*
 * A calendar that cannot be read (an expired token, a revoked consent, a provider outage) must not
 * reach the tablet as an empty day: an empty day reads as a free room. The API answers with a
 * stable error code instead, and the failure is never cached.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-05 10:00:00', 'UTC'));
    config(['services.events.cache_enabled' => true]);
    Cache::flush();

    $this->user = User::factory()->create();
    $this->workspace = $this->user->primaryWorkspace();
    $this->device = Device::factory()->create(['user_id' => $this->user->id, 'workspace_id' => $this->workspace->id]);
    $this->calendar = Calendar::factory()->create([
        'user_id' => $this->user->id,
        'workspace_id' => $this->workspace->id,
        'calendar_id' => 'room@example.com',
    ]);
    $this->display = Display::factory()->create([
        'user_id' => $this->user->id,
        'workspace_id' => $this->workspace->id,
        'calendar_id' => $this->calendar->id,
        'status' => 'active',
        'name' => 'Horizon',
    ]);
    $this->device->update(['display_id' => $this->display->id]);
});

function useGoogle($test): void
{
    $account = GoogleAccount::factory()->create(['user_id' => $test->user->id]);
    $test->calendar->update(['google_account_id' => $account->id]);
}

function useOutlookRoom($test): void
{
    $account = OutlookAccount::factory()->create(['user_id' => $test->user->id]);
    Room::factory()->create([
        'user_id' => $test->user->id,
        'workspace_id' => $test->workspace->id,
        'calendar_id' => $test->calendar->id,
        'email_address' => 'room@example.com',
    ]);
    $test->calendar->update(['outlook_account_id' => $account->id]);
}

function googleMeeting(): Event
{
    $event = new Event;
    $event->setId('g-1');
    $event->setSummary('Planning');
    $event->setStatus('confirmed');
    $event->setStart(new EventDateTime(['dateTime' => now()->addHour()->toIso8601String()]));
    $event->setEnd(new EventDateTime(['dateTime' => now()->addHours(2)->toIso8601String()]));

    return $event;
}

it('answers calendar_unavailable when the Google calendar cannot be read', function () {
    useGoogle($this);
    $google = Mockery::mock(GoogleService::class);
    $google->shouldReceive('fetchEvents')->andThrow(new Exception('invalid_grant'));
    $this->app->instance(GoogleService::class, $google);

    $this->actingAs($this->device)
        ->getJson("/api/displays/{$this->display->id}/data")
        ->assertStatus(503)
        ->assertJson([
            'error_code' => 'calendar_unavailable',
            'display' => ['name' => $this->display->display_name ?: $this->display->name],
        ]);
});

it('answers calendar_unavailable when the Outlook room cannot be read', function () {
    useOutlookRoom($this);
    $outlook = Mockery::mock(OutlookService::class);
    $outlook->shouldReceive('fetchEventsByUser')->andThrow(new Exception('Token refresh failed'));
    $this->app->instance(OutlookService::class, $outlook);

    $this->actingAs($this->device)
        ->getJson("/api/displays/{$this->display->id}/data")
        ->assertStatus(503)
        ->assertJson(['error_code' => 'calendar_unavailable']);

    $this->actingAs($this->device)
        ->getJson("/api/displays/{$this->display->id}/events")
        ->assertStatus(503)
        ->assertJson(['error_code' => 'calendar_unavailable']);

    $this->actingAs($this->device)
        ->getJson('/api/events')
        ->assertStatus(503)
        ->assertJson(['error_code' => 'calendar_unavailable']);
});

it('does not cache a failed read, so the next request reads the calendar again', function () {
    useGoogle($this);
    EventSubscription::factory()->create(['display_id' => $this->display->id]);

    $google = Mockery::mock(GoogleService::class);
    $google->shouldReceive('fetchEvents')->once()->andThrow(new Exception('invalid_grant'));
    $google->shouldReceive('fetchEvents')->once()->andReturn([googleMeeting()]);
    $this->app->instance(GoogleService::class, $google);

    $this->actingAs($this->device)
        ->getJson("/api/displays/{$this->display->id}/data")
        ->assertStatus(503);

    // The next tablet poll, a minute later, reads the calendar again.
    $this->travel(61)->seconds();

    $events = $this->actingAs($this->device)
        ->getJson("/api/displays/{$this->display->id}/data")
        ->assertOk()
        ->json('data.events');

    expect($events)->toHaveCount(1)
        ->and($events[0]['summary'])->toBe('Planning');
});

it('still answers an empty day when the calendar is readable and empty', function () {
    useGoogle($this);
    $google = Mockery::mock(GoogleService::class);
    $google->shouldReceive('fetchEvents')->andReturn([]);
    $this->app->instance(GoogleService::class, $google);

    $this->actingAs($this->device)
        ->getJson("/api/displays/{$this->display->id}/data")
        ->assertOk()
        ->assertJsonPath('data.events', []);
});

it('does not ask the provider again within the minute after a failed read', function () {
    useGoogle($this);
    $google = Mockery::mock(GoogleService::class);
    $google->shouldReceive('fetchEvents')->once()->andThrow(new Exception('invalid_grant'));
    $this->app->instance(GoogleService::class, $google);

    // A tablet, a board and the cache warmer can all ask within the same minute: one provider call.
    foreach (range(1, 3) as $ignored) {
        $this->actingAs($this->device)
            ->getJson("/api/displays/{$this->display->id}/data")
            ->assertStatus(503)
            ->assertJson(['error_code' => 'calendar_unavailable']);
    }
});

it('reads the calendar again at once after the account is reconnected', function () {
    useGoogle($this);
    $google = Mockery::mock(GoogleService::class);
    $google->shouldReceive('fetchEvents')->once()->andThrow(new Exception('invalid_grant'));
    $google->shouldReceive('fetchEvents')->once()->andReturn([googleMeeting()]);
    $this->app->instance(GoogleService::class, $google);

    $this->actingAs($this->device)
        ->getJson("/api/displays/{$this->display->id}/data")
        ->assertStatus(503);

    // An admin reconnects the account in the portal, which stores a new token. A tap on refresh
    // a few seconds later must not get the remembered failure of the old token.
    $this->travel(5)->seconds();
    GoogleAccount::find($this->calendar->fresh()->google_account_id)
        ->update(['token' => 'reconnected-token', 'status' => 'connected']);

    $this->actingAs($this->device)
        ->getJson("/api/displays/{$this->display->id}/data")
        ->assertOk()
        ->assertJsonPath('data.events.0.summary', 'Planning');
});

it('refuses a tablet booking with calendar_unavailable when the calendar cannot be read', function () {
    $displays = Mockery::mock(DisplayService::class);
    $displays->shouldReceive('validateDisplayPermission')->andReturn(new PermissionResult(true));
    $this->app->instance(DisplayService::class, $displays);

    $events = Mockery::mock(EventService::class);
    $events->shouldReceive('bookRoom')->andThrow(CalendarUnavailable::because(new Exception('invalid_grant')));
    $this->app->instance(EventService::class, $events);

    $this->actingAs($this->device)
        ->postJson("/api/displays/{$this->display->id}/book", ['duration' => 30])
        ->assertStatus(503)
        ->assertJson(['error_code' => 'calendar_unavailable']);
});
