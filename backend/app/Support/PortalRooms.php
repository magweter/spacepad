<?php

namespace App\Support;

use App\Models\Device;
use App\Models\Display;
use Illuminate\Support\Collection;

/**
 * A room as the portal shows it live (the overview's key figures and the Live view): its tablet,
 * today's events from the cache and what the signed-in user may do with them.
 *
 * Events come from the cache the displays already fill, so this never calls a calendar provider.
 * Call PortalEvents::reset() once per request before reading rooms.
 */
final class PortalRooms
{
    /** A tablet that has not been heard from in this many minutes counts as offline. */
    public const ONLINE_MINUTES = 10;

    /**
     * Every display of a workspace as a room, sorted by name.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function forWorkspace(string $workspaceId): array
    {
        $displays = Display::where('workspace_id', $workspaceId)->with(['calendar', 'profile'])->orderBy('name')->get();
        $devices = Device::where('workspace_id', $workspaceId)->get();

        return $displays->map(fn (Display $display) => self::room($display, $devices))->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    public static function room(Display $display, Collection $devices): array
    {
        $own = $devices->filter(fn (Device $d) => $d->display_id === $display->id)->sortByDesc('last_activity_at')->values();
        $device = $own->first();
        $deviceRow = fn (Device $d) => [
            'name' => $d->name,
            'online' => $d->last_activity_at?->gt(now()->subMinutes(self::ONLINE_MINUTES)) ?? false,
            'lastSeen' => $d->last_activity_at?->diffForHumans(),
            ...TabletAppVersion::forDevice($d),
        ];
        $cached = PortalEvents::for($display);
        $grace = $cached !== null && $display->isCheckInEnabled() ? $display->getCheckInGracePeriod() : null;

        return [
            'id' => $display->id,
            'name' => $display->display_name ?: $display->name,
            'status' => $display->status?->value,
            'pausedForPlan' => $display->isPausedForPlan(),
            'device' => $device ? $deviceRow($device) : null,
            // Every tablet showing this display, for the Devices column.
            'devices' => $own->map($deviceRow)->all(),
            'lastSync' => $display->last_sync_at?->diffForHumans(),
            'hasData' => $cached !== null,
            'error' => $cached === null && PortalEvents::failed($display) ? 'the calendar could not be read' : null,
            // Sent in UTC: the browser places them on its own day.
            'events' => collect($cached ?? [])
                ->filter(fn ($e) => $e->end?->gt(now()->subDay()) && $e->start?->lt(now()->addDay()))
                ->map(fn ($e) => PortalSchedule::event($e, $grace, auth()->user()))
                ->sortBy('start')->values()->all(),
            'location' => $display->location,
            // The basics anyone who manages the display can change, Pro or not: see the Edit window.
            'edit' => [
                'name' => $display->name,
                'displayName' => $display->display_name,
                'location' => $display->location,
                'capacity' => $display->capacity,
                'url' => route('displays.update', $display),
                'calendar' => $display->calendar?->name,
                'calendarOptions' => route('displays.calendar.options', $display),
            ],
            'calendar' => $display->calendar ? [
                'name' => $display->calendar->name,
                'provider' => match (true) {
                    $display->calendar->outlook_account_id !== null => 'Microsoft 365',
                    $display->calendar->google_account_id !== null => 'Google Workspace',
                    $display->calendar->caldav_account_id !== null => 'CalDAV',
                    default => null,
                },
            ] : null,
            'profile' => $display->profile?->name,
            'url' => route('displays.configure', $display),
            'actions' => PortalSchedule::actions($display, auth()->user()),
            'urls' => [
                'book' => route('schedule.book', $display),
                // The display's own actions, as on the Displays page.
                'configure' => route('displays.configure', $display),
                'details' => route('displays.index', ['display' => $display->id]),
                // The same details as JSON, for the details window on the overview.
                'detailsData' => route('displays.details', $display),
                'status' => route('displays.updateStatus', $display),
                'makeActive' => route('displays.makeActive', $display),
                'delete' => route('displays.delete', $display),
                // Base for an event's actions: {events}/{id}/check-in, /extend, and DELETE {events}/{id}.
                'events' => url("/schedule/{$display->id}/events"),
            ],
        ];
    }
}
