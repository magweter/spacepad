<?php

use App\E2E\GoogleGateway;
use App\E2E\OutlookGateway;
use App\Enums\DisplayStatus;
use App\Helpers\DisplaySettings;
use App\Enums\EventSource;
use App\Enums\EventStatus;
use App\Models\Display;
use App\Models\Event;
use App\Services\EventService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\E2E\FakeProviderGateway;

use function Tests\Support\E2E\e2eDisplay;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['settings.is_self_hosted' => false]);
    app()->detectEnvironment(fn () => 'local');
    $this->display = e2eDisplay();
    $this->display->workspace->update(['is_unlimited' => true]);
    $this->display->update(['status' => DisplayStatus::ACTIVE]);
    DisplaySettings::setBookingEnabled($this->display, true);
    config(['e2e.secret' => 's', 'e2e.displays' => [$this->display->id]]);
    $this->gateway = new FakeProviderGateway;
    app()->instance(GoogleGateway::class, $this->gateway);
    app()->instance(OutlookGateway::class, $this->gateway);
    $this->h = ['X-E2E-Secret' => 's'];
    $this->base = "/e2e/displays/{$this->display->id}";
});

it('books through the real portal route', function () {
    $this->mock(EventService::class)->shouldReceive('bookRoom')->once()
        ->withArgs(fn ($displayId, $userId, $summary) => $displayId === $this->display->id && $userId === $this->display->user_id && $summary === 'E2E-r-5');

    $this->postJson("{$this->base}/portal-book", ['title' => 'E2E-r-5', 'start' => now()->toIso8601String(), 'end' => now()->addMinutes(30)->toIso8601String()], $this->h)
        ->assertOk()->assertJsonPath('status', 200)->assertJsonPath('body.message', 'Booked.');
});

it('passes the portal refusal through on a conflict', function () {
    $this->mock(EventService::class)->shouldReceive('bookRoom')->andThrow(new Exception('Room is not available, booking not allowed'));

    $this->postJson("{$this->base}/portal-book", ['title' => 'E2E-r-F3', 'start' => now()->toIso8601String(), 'end' => now()->addMinutes(30)->toIso8601String()], $this->h)
        ->assertOk()->assertJsonPath('status', 422)->assertJsonPath('body.message', 'Room is not available, booking not allowed');
});

it('passes the portal refusal through on a paused room', function () {
    $this->display->update(['status' => DisplayStatus::DEACTIVATED]);
    $this->mock(EventService::class)->shouldNotReceive('bookRoom');

    $this->postJson("{$this->base}/portal-book", ['title' => 'E2E-r-8', 'start' => now()->toIso8601String(), 'end' => now()->addMinutes(30)->toIso8601String()], $this->h)
        ->assertOk()->assertJsonPath('status', 403);
});

it('refuses a portal booking without the E2E- prefix', function () {
    $this->mock(EventService::class)->shouldNotReceive('bookRoom');

    $this->postJson("{$this->base}/portal-book", ['title' => 'Real', 'start' => now()->toIso8601String(), 'end' => now()->addMinutes(30)->toIso8601String()], $this->h)
        ->assertUnprocessable();
});

it('restores settings to what they were before the first change', function () {
    DisplaySettings::setCheckInEnabled($this->display, false);
    DisplaySettings::setTheme($this->display, 'classic');

    $this->putJson("{$this->base}/settings", ['booking' => false, 'checkIn' => true, 'theme' => 'glass'], $this->h)->assertOk();
    $this->putJson("{$this->base}/settings", ['booking' => true, 'extend' => false, 'futureBooking' => true, 'allDayBlocking' => true], $this->h)->assertOk();
    $changed = [DisplaySettings::isCheckInEnabled($this->display), DisplaySettings::getTheme($this->display)];
    $this->postJson("{$this->base}/settings/restore", [], $this->h)->assertOk();

    $d = Display::find($this->display->id);
    expect($changed)->toBe([true, 'glass'])
        ->and(DisplaySettings::isBookingEnabled($d))->toBeTrue()
        ->and(DisplaySettings::isCheckInEnabled($d))->toBeFalse()
        ->and(DisplaySettings::getTheme($d))->toBe('classic');
});

it('pauses and unpauses back to the previous status', function () {
    $this->postJson("{$this->base}/pause", [], $this->h)->assertOk();
    $paused = Display::find($this->display->id)->status;
    $this->postJson("{$this->base}/unpause", [], $this->h)->assertOk();

    expect($paused)->toBe(DisplayStatus::DEACTIVATED)
        ->and(Display::find($this->display->id)->status)->toBe(DisplayStatus::ACTIVE);
});

it('reports the room busy for a non-E2E meeting and free for an E2E leftover', function () {
    $this->gateway->own['a'] = ['id' => 'a', 'title' => 'E2E-old-1', 'start' => now()->subMinutes(5)->toIso8601String(), 'end' => now()->addMinutes(10)->toIso8601String(), 'allDay' => false];
    $free = $this->getJson("{$this->base}/room-status", $this->h)->assertOk()->json();

    $this->gateway->own['b'] = ['id' => 'b', 'title' => 'Board meeting', 'start' => now()->addMinutes(20)->toIso8601String(), 'end' => now()->addMinutes(50)->toIso8601String(), 'allDay' => false];
    $busy = $this->getJson("{$this->base}/room-status", $this->h)->assertOk()->json();

    expect($free['busyNow'])->toBeFalse()
        ->and($busy['busyNow'])->toBeTrue()
        ->and($busy['blocking'][0]['title'])->toBe('Board meeting');
});

it('does not count an E2E meeting the room shows under its organiser name as busy', function () {
    // A Microsoft 365 room mailbox replaces the subject with the organiser's name.
    $start = now()->subMinutes(5)->toIso8601String();
    $end = now()->addMinutes(25)->toIso8601String();
    $this->gateway->own['a'] = ['id' => 'a', 'title' => 'E2E-run-2', 'start' => $start, 'end' => $end, 'allDay' => false];
    $this->gateway->room = [['id' => 'r1', 'title' => 'Test Organiser', 'start' => $start, 'end' => $end, 'allDay' => false]];
    $free = $this->getJson("{$this->base}/room-status", $this->h)->assertOk()->json();

    $this->gateway->room[] = ['id' => 'r2', 'title' => 'Test Organiser', 'start' => now()->addMinutes(30)->toIso8601String(), 'end' => now()->addMinutes(50)->toIso8601String(), 'allDay' => false];
    $busy = $this->getJson("{$this->base}/room-status", $this->h)->assertOk()->json();

    expect($free['busyNow'])->toBeFalse()
        ->and($busy['busyNow'])->toBeTrue();
});

it('does not count a Spacepad booking of the E2E display as busy', function () {
    // Its own copy may already be gone while Exchange still lists the room's copy, under the organiser's name.
    $start = now()->addMinutes(40)->startOfMinute();
    Event::create([
        'display_id' => $this->display->id, 'user_id' => $this->display->user_id, 'calendar_id' => $this->display->calendar_id,
        'external_id' => 'x1', 'status' => EventStatus::CONFIRMED, 'source' => EventSource::OUTLOOK,
        'start' => $start, 'end' => $start->copy()->addMinutes(30), 'summary' => 'E2E-run-5', 'timezone' => 'UTC',
    ]);
    $this->gateway->room = [['id' => 'r1', 'title' => 'Test Organiser', 'start' => $start->toIso8601String(), 'end' => $start->copy()->addMinutes(30)->toIso8601String(), 'allDay' => false]];

    expect($this->getJson("{$this->base}/room-status", $this->h)->assertOk()->json('busyNow'))->toBeFalse();
});

it('does not count the room copy of an E2E meeting that was already deleted as busy', function () {
    // Exchange removes the room's copy some time after the organiser's copy is deleted.
    $start = now()->addMinutes(2)->startOfMinute();
    $end = $start->copy()->addMinutes(20);
    $id = $this->postJson("{$this->base}/provider-events", ['title' => 'E2E-run-7c', 'start' => $start->toIso8601String(), 'end' => $end->toIso8601String()], $this->h)->json('id');
    $this->deleteJson("{$this->base}/provider-events/{$id}", [], $this->h)->assertOk();
    $this->gateway->room = [['id' => 'r1', 'title' => 'Test Organiser', 'start' => $start->toIso8601String(), 'end' => $end->toIso8601String(), 'allDay' => false]];

    expect($this->getJson("{$this->base}/room-status", $this->h)->assertOk()->json('busyNow'))->toBeFalse();
});

it('returns a connect code that POST /api/auth/login accepts', function () {
    $code = $this->postJson("{$this->base}/connect-code", [], $this->h)->assertOk()->json('code');

    $this->postJson('/api/auth/login', ['code' => $code, 'uid' => 'e2e-device-1', 'name' => 'E2E'])->assertOk();
});

it('reports the calendar account status', function () {
    $this->getJson("{$this->base}/account-status", $this->h)->assertOk()->assertJsonPath('status', 'connected');
});

it('shows meeting titles and organisers for the run and restores them after', function () {
    DisplaySettings::setShowMeetingTitle($this->display, false);
    DisplaySettings::setShowOrganizerEnabled($this->display, false);

    $this->putJson("{$this->base}/settings", ['showTitle' => true, 'showOrganizer' => true], $this->h)->assertOk();
    $during = [DisplaySettings::getShowMeetingTitle($this->display), DisplaySettings::isShowOrganizerEnabled($this->display)];
    $this->postJson("{$this->base}/settings/restore", [], $this->h)->assertOk();

    $d = Display::find($this->display->id);
    expect($during)->toBe([true, true])
        ->and(DisplaySettings::getShowMeetingTitle($d))->toBeFalse()
        ->and(DisplaySettings::isShowOrganizerEnabled($d))->toBeFalse();
});
