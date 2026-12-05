<?php

namespace App\Http\Controllers\E2E;

use App\E2E\E2EGuard;
use App\Enums\DisplayStatus;
use App\Helpers\DisplaySettings;
use App\Http\Controllers\Controller;
use App\Models\Display;
use App\Models\Event;
use App\Services\EventService;
use App\Support\LocalDay;
use App\Support\PortalSchedule;
use Illuminate\Support\Carbon;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

/** The portal side of the end-to-end tests: everything a person does in the portal, as the display's owner. */
class PortalFixtureController extends Controller
{
    /** Settings the suite may toggle: key => [getter, setter]. */
    private const SETTINGS = [
        'booking' => ['isBookingEnabled', 'setBookingEnabled'],
        'checkIn' => ['isCheckInEnabled', 'setCheckInEnabled'],
        'theme' => ['getTheme', 'setTheme'],
        'allDayBlocking' => ['isAllDayEventsBlocking', 'setAllDayEventsBlocking'],
        'extend' => ['isExtendEnabled', 'setExtendEnabled'],
        'futureBooking' => ['isFutureBookingEnabled', 'setFutureBookingEnabled'],
        'showTitle' => ['getShowMeetingTitle', 'setShowMeetingTitle'],
        'showOrganizer' => ['isShowOrganizerEnabled', 'setShowOrganizerEnabled'],
    ];

    public function connectCode(string $display): JsonResponse
    {
        $display = E2EGuard::display($display);

        return response()->json(['code' => $display->workspace->getConnectCode($display->user)]);
    }

    /**
     * Books through the portal's own route and middleware, signed in as the display's owner,
     * and returns what the portal answered: {status, body}.
     */
    public function book(Request $request, string $display): JsonResponse
    {
        $display = E2EGuard::display($display);
        $data = $request->validate(['title' => 'required|string', 'start' => 'required|date', 'end' => 'required|date']);
        E2EGuard::title($data['title']);

        Auth::guard('web')->login($display->user);
        // Only for this internal request, in this process: the portal form would send a token.
        ValidateCsrfToken::except(['schedule/*']);

        $inner = Request::create(route('schedule.book', $display, false), 'POST', [
            'start' => $data['start'],
            'end' => $data['end'],
            'summary' => $data['title'],
        ], server: ['HTTP_ACCEPT' => 'application/json']);

        $response = app()->handle($inner);

        return response()->json([
            'status' => $response->getStatusCode(),
            'body' => json_decode((string) $response->getContent(), true),
        ]);
    }

    /** What the portal schedule shows for this room on a day, built from the same parts as the day view. */
    public function schedule(Request $request, string $display, EventService $events): JsonResponse
    {
        $display = E2EGuard::display($display);
        $data = $request->validate(['date' => 'required|date_format:Y-m-d', 'offset' => 'required|integer|between:-840,840']);

        $grace = $display->isCheckInEnabled() ? $display->getCheckInGracePeriod() : null;
        $list = $events->getEventsForDisplay(
            $display->id,
            Carbon::parse($data['date'])->startOfDay(),
            LocalDay::fromDateAndOffset($data['date'], (int) $data['offset']),
        )->map(fn ($e) => PortalSchedule::event($e, $grace, $display->user))->sortBy('start')->values()->all();

        return response()->json(['events' => $list]);
    }

    public function settings(Request $request, string $display): JsonResponse
    {
        $display = E2EGuard::display($display);
        $data = $request->validate([
            'booking' => 'boolean', 'checkIn' => 'boolean', 'allDayBlocking' => 'boolean',
            'extend' => 'boolean', 'futureBooking' => 'boolean', 'showTitle' => 'boolean', 'showOrganizer' => 'boolean',
            'theme' => 'string|in:'.implode(',', array_keys(DisplaySettings::THEMES)),
        ]);

        $key = "e2e:settings:{$display->id}";
        $saved = Cache::get($key, []);
        foreach ($data as $name => $value) {
            [$get, $set] = self::SETTINGS[$name];
            $saved[$name] ??= DisplaySettings::$get($display);
            DisplaySettings::$set($display, $value);
        }
        Cache::forever($key, $saved);

        return response()->json(['ok' => true]);
    }

    public function restoreSettings(string $display): JsonResponse
    {
        return response()->json(['restored' => self::restore(E2EGuard::display($display))]);
    }

    /** Puts every setting the suite changed back; returns what it restored. */
    public static function restore(Display $display): array
    {
        $saved = Cache::pull("e2e:settings:{$display->id}", []);
        foreach ($saved as $name => $value) {
            DisplaySettings::{self::SETTINGS[$name][1]}($display, $value);
        }

        return array_keys($saved);
    }

    public function pause(string $display): JsonResponse
    {
        $display = E2EGuard::display($display);
        Cache::add("e2e:status:{$display->id}", $display->status->value);
        $display->update(['status' => DisplayStatus::DEACTIVATED]);

        return response()->json(['ok' => true]);
    }

    public function unpause(string $display): JsonResponse
    {
        return response()->json(['unpaused' => self::unpauseDisplay(E2EGuard::display($display))]);
    }

    public static function unpauseDisplay(Display $display): bool
    {
        $previous = Cache::pull("e2e:status:{$display->id}");
        if ($previous === null) {
            return false;
        }
        $display->update(['status' => DisplayStatus::from($previous)]);

        return true;
    }

    /** Whether anything other than an E2E leftover holds the room in the coming hour. */
    public function roomStatus(string $display): JsonResponse
    {
        $display = E2EGuard::display($display);
        $from = now();
        $to = now()->addHour();

        $gateway = E2EGuard::gateway($display);
        // A Microsoft 365 room shows our meetings under the organiser's name, so an E2E meeting is
        // also recognised by its times in the organiser's own calendar.
        $ours = collect($gateway->listOwn($display, $from->copy()->subDay(), $to))
            ->filter(fn (array $e) => E2EGuard::isOurs($e))
            ->map(fn (array $e) => Carbon::parse($e['start'])->getTimestamp().'-'.Carbon::parse($e['end'])->getTimestamp())
            // Bookings Spacepad made for this test display: Exchange may still list the room's copy
            // after the organiser's copy is gone.
            ->merge(Event::query()->where('display_id', $display->id)->get()
                ->map(fn (Event $e) => $e->start->getTimestamp().'-'.$e->end->getTimestamp()))
            ->flip();

        $blocking = collect($gateway->list($display, $from->copy()->subDay(), $to))
            ->reject(fn (array $e) => E2EGuard::isOurs($e)
                || $ours->has(Carbon::parse($e['start'])->getTimestamp().'-'.Carbon::parse($e['end'])->getTimestamp()))
            ->filter(fn (array $e) => Carbon::parse($e['start'])->lt($to) && Carbon::parse($e['end'])->gt($from))
            ->map(fn (array $e) => ['title' => $e['title'], 'start' => $e['start'], 'end' => $e['end']])
            ->values();

        return response()->json(['busyNow' => $blocking->isNotEmpty(), 'blocking' => $blocking]);
    }

    public function accountStatus(string $display): JsonResponse
    {
        $display = E2EGuard::display($display);
        $account = $display->calendar->googleAccount ?? $display->calendar->outlookAccount;

        return response()->json(['status' => $account->fresh()->status->value]);
    }
}
