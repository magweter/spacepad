<?php

use App\Data\PermissionResult;
use App\Exceptions\BookingConflict;
use App\Exceptions\CalendarUnavailable;
use App\Models\Device;
use App\Models\Display;
use App\Models\GoogleAccount;
use App\Models\User;
use App\Services\DisplayService;
use App\Services\EventService;
use App\Services\GoogleService;
use Google\Service\Calendar\CalendarListEntry;
use Google\Service\Exception as GoogleServiceException;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

uses(RefreshDatabase::class);

/**
 * Errors a calendar provider returns because of the customer's own setup (a personal
 * account without rooms, a deleted calendar) are handled, not reported to Sentry.
 */
function expectNothingReported(): void
{
    test()->mock(ExceptionHandler::class)->shouldNotReceive('report');
}

test('a personal google account without a directory still lists its calendars', function () {
    $user = User::factory()->active()->create();
    $account = GoogleAccount::factory()->create(['user_id' => $user->id]);

    $calendar = new CalendarListEntry;
    $calendar->setId('me@gmail.com');
    $calendar->setSummary('My calendar');

    $this->mock(GoogleService::class, function ($mock) use ($calendar) {
        $mock->shouldReceive('fetchRooms')->once()->andThrow(new GoogleServiceException('Resource Not Found', 404));
        $mock->shouldReceive('fetchCalendars')->once()->andReturn([$calendar]);
    });

    $this->actingAs($user)
        ->getJson(route('setup.first-display.resources', ['provider' => 'google', 'account' => $account->id]))
        ->assertOk()
        ->assertJson([
            'rooms' => [],
            'calendars' => [['id' => 'me@gmail.com', 'name' => 'My calendar']],
            'error' => null,
        ]);
});

test('a google directory server error is still reported', function () {
    $user = User::factory()->active()->create();
    $account = GoogleAccount::factory()->create(['user_id' => $user->id]);

    $this->mock(GoogleService::class, function ($mock) {
        $mock->shouldReceive('fetchRooms')->once()->andThrow(new GoogleServiceException('Backend Error', 500));
        $mock->shouldNotReceive('fetchCalendars');
    });

    $this->actingAs($user)
        ->getJson(route('setup.first-display.resources', ['provider' => 'google', 'account' => $account->id]))
        ->assertOk()
        ->assertJsonPath('error', 'We could not load your rooms and calendars. Try again, or reconnect the account.');
});

/**
 * Booking from the tablet: a taken slot is a 409 and a calendar that is gone a 422, each
 * with a message the tablet shows as is. Neither goes to Sentry (SPACEPAD-1G, SPACEPAD-46).
 */
function bookingDevice(): array
{
    $user = User::factory()->active()->create();
    $display = Display::factory()->create([
        'user_id' => $user->id,
        'workspace_id' => $user->primaryWorkspace()->id,
        'status' => 'active',
    ]);
    $device = Device::factory()->create([
        'user_id' => $user->id,
        'workspace_id' => $user->primaryWorkspace()->id,
        'display_id' => $display->id,
    ]);

    test()->mock(DisplayService::class)
        ->shouldReceive('validateDisplayPermission')->andReturn(new PermissionResult(true));

    return [$device, $display];
}

test('a tablet booking on a taken slot is a 409 and is not reported', function () {
    [$device, $display] = bookingDevice();
    $this->mock(EventService::class)
        ->shouldReceive('bookRoom')->once()->andThrow(new BookingConflict);
    expectNothingReported();

    $this->actingAs($device)->postJson("/api/displays/{$display->id}/book", ['duration' => 30])
        ->assertStatus(409)
        ->assertJsonPath('message', 'Room could not be booked. There may be conflicting events during this time period. Please try a different time or duration.');
});

test('a tablet booking on a calendar that is gone says so and is not reported', function () {
    [$device, $display] = bookingDevice();
    $this->mock(EventService::class)
        ->shouldReceive('bookRoom')->once()
        ->andThrow(CalendarUnavailable::because(new GoogleServiceException('Not Found', 404)));
    expectNothingReported();

    // The same answer as a calendar that cannot be read, so the tablet shows "Calendar unavailable".
    $this->actingAs($device)->postJson("/api/displays/{$display->id}/book", ['duration' => 30])
        ->assertStatus(503)
        ->assertJsonPath('error_code', 'calendar_unavailable');
});

test('a google 404 on creating an event becomes a calendar unavailable error', function () {
    expect(CalendarUnavailable::isCause(new GoogleServiceException('Not Found', 404)))->toBeTrue()
        ->and(CalendarUnavailable::isCause(new GoogleServiceException('Backend Error', 500)))->toBeFalse();
});

/**
 * SPACEPAD-1W: Microsoft fails a new subscription when its validation call to our webhook
 * is not answered, so that call is never throttled. Notifications still are.
 */
test('outlook webhook validation is never throttled', function () {
    $request = Request::create('/api/webhook/outlook?validationToken=check', 'POST');

    expect(RateLimiter::limiter('webhooks')($request))->toBeInstanceOf(Unlimited::class);

    $this->postJson('/api/webhook/outlook?validationToken=check')
        ->assertOk()
        ->assertSee('check');
});

test('outlook webhook notifications are still throttled per ip', function () {
    $request = Request::create('/api/webhook/outlook', 'POST');

    $limit = RateLimiter::limiter('webhooks')($request);

    expect($limit->maxAttempts)->toBe(300);
});
