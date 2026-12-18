<?php

namespace App\Services;

use App\Enums\EventSource;
use App\Enums\EventStatus;
use App\Enums\OutlookBookingMethod;
use App\Enums\PermissionType;
use App\Exceptions\BookingConflict;
use App\Exceptions\CalendarUnavailable;
use App\Helpers\DisplaySettings;
use App\Models\Calendar;
use App\Models\Display;
use App\Models\Event;
use App\Support\LocalDay;
use Exception;
use Google\Service\Calendar\Event as GoogleEvent;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EventService
{
    /** How long a failed provider read is remembered before the provider is asked again. */
    private const UNAVAILABLE_SECONDS = 50;

    public function __construct(
        protected OutlookService $outlookService,
        protected GoogleService $googleService,
        protected CalDAVService $caldavService,
    ) {}

    /**
     * Fetch events for a display, without storing external events in the database.
     *
     * @param  Display|string  $display  Display model (ideally with event_subscriptions_count loaded) or display ID.
     *
     * @throws Exception
     */
    public function getEventsForDisplay($display, ?Carbon $forDate = null, ?LocalDay $day = null): Collection
    {
        $display = Display::query()
            ->withCount(['eventSubscriptions' => function ($query) {
                // Only count active subscriptions (exclude pending retry placeholders)
                $query->where('subscription_id', 'not like', 'pending_%');
            }])
            ->findOrFail($display);

        // When fetching for a specific date, skip caching and side-effects.
        if ($forDate !== null) {
            if ($day === null) {
                // The caller did not state its timezone (an older app build). Keep the previous
                // contract: hand back a day either side and let the client clamp, so nothing near
                // its local midnight goes missing.
                return $this->applyDisplayPolicies($this->getAllEvents(
                    $display,
                    $forDate->copy()->subDay()->startOfDay(),
                    $forDate->copy()->addDay()->endOfDay()
                ), $display);
            }

            [$fetchStart, $fetchEnd] = $day->fetchRange();

            return $this->clampToDay($this->applyDisplayPolicies($this->getAllEvents($display, $fetchStart, $fetchEnd), $display), $day);
        }

        // For the status screen the day always matters: a client that does not state one gets the
        // server's day rather than a wide range, because anything beyond today reads on the tablet
        // as if it were happening now.
        $day ??= LocalDay::serverDay(Carbon::now());

        // Update last sync timestamp
        $display->updateLastSyncAt();

        // Release DB events (custom / tablet bookings) that have not been checked in
        $this->processExpiredCheckIns($display);

        // Cache events if caching is enabled and the display has an active event subscription.
        // Displays with active webhook subscriptions use a long TTL (15 min) — the webhook
        // will invalidate the cache when events change.
        // Displays without active subscriptions (no webhook) use a short TTL (2 min) to
        // prevent hammering the Microsoft 365 / Google API on every page load for boards
        // that include many displays, while still staying reasonably fresh.
        $cacheEnabled = config('services.events.cache_enabled');
        if ($cacheEnabled && $display->event_subscriptions_count > 0) {
            $events = cache()->remember(
                key: $display->getEventsCacheKey(),
                ttl: $this->jitteredCacheTtl(15),
                callback: function () use ($display) {
                    logger()->info('Fetching events from API (cache miss)', [
                        'display_id' => $display->id,
                        'display_name' => $display->name,
                    ]);

                    return $this->getAllEvents($display);
                }
            );
        } elseif ($cacheEnabled) {
            $events = cache()->remember(
                key: $display->getEventsCacheKey().':fallback',
                ttl: $this->jitteredCacheTtl(2),
                callback: function () use ($display) {
                    logger()->info('Fetching events from API (no event subscription)', [
                        'display_id' => $display->id,
                        'display_name' => $display->name,
                    ]);

                    return $this->getAllEvents($display);
                }
            );
        } else {
            logger()->info('Fetching events from API (caching disabled)', [
                'display_id' => $display->id,
                'display_name' => $display->name,
            ]);

            $events = $this->getAllEvents($display);
        }

        // The cached collection deliberately spans more than a day so tablets in different
        // timezones can share it; narrowing to the caller's day happens here, per request.
        return $this->clampToDay($this->applyDisplayPolicies($events, $display), $day);
    }

    /**
     * Apply the display's own settings to a collection of events.
     *
     * This runs after the cache rather than inside getAllEvents(), so the cached collection does not
     * depend on any setting: changing one, on the display or on its profile, takes effect on the
     * next request without having to find and clear every cache entry it touches.
     */
    private function applyDisplayPolicies(Collection $events, Display $display): Collection
    {
        if (DisplaySettings::isAllDayEventsBlocking($display)) {
            return $events;
        }

        return $events->reject(fn (Event $event) => $event->isAllDay())->values();
    }

    /**
     * A calendar date's midnight on the server's clock, in UTC.
     */
    private function serverMidnightOf(string $date): Carbon
    {
        return Carbon::createFromFormat('Y-m-d', substr($date, 0, 10), config('app.timezone'))
            ->startOfDay()
            ->utc();
    }

    /**
     * A cache TTL with up to 20% of extra spread added on top.
     *
     * The TTL is anchored to the moment of the cache miss, so displays that miss together stay
     * phase-locked: the whole fleet re-expires inside the same window, misses together again, and
     * sets the same TTL once more. One event that empties every entry at once — a cache flush, or a
     * restart on a non-persistent store — is enough to enter that state, and nothing pulls it apart
     * again, so every cycle from then on lands as a burst of external calendar calls.
     *
     * The extra seconds are per entry, which is what breaks the lock: each cycle spreads the fleet
     * a little further apart until the misses are distributed across the whole interval.
     */
    /**
     * Fill the display's event cache when it is empty, so the portal pages and boards that only
     * read it have something to show. Uses the same key and lifetime getEventsForDisplay() would,
     * so a tablet asking afterwards is served from it. Returns whether the calendar was asked.
     */
    public function warmCache(Display $display): bool
    {
        if (! config('services.events.cache_enabled')) {
            return false;
        }

        $display->loadCount(['eventSubscriptions' => function ($query) {
            $query->where('subscription_id', 'not like', 'pending_%');
        }]);

        $subscribed = $display->event_subscriptions_count > 0;
        $key = $subscribed ? $display->getEventsCacheKey() : $display->getEventsCacheKey().':fallback';

        if (Cache::has($key)) {
            return false;
        }

        Cache::put($key, $this->getAllEvents($display), $this->jitteredCacheTtl($subscribed ? 15 : 2));

        return true;
    }

    private function jitteredCacheTtl(int $minutes): Carbon
    {
        $spread = (int) ceil($minutes * 60 * 0.2);

        return now()->addMinutes($minutes)->addSeconds(random_int(0, $spread));
    }

    /**
     * Keep only the events that touch the given day.
     *
     * Overlap rather than containment: a meeting running across midnight belongs to both days, and
     * dropping it would make a room look free while it is in use.
     */
    private function clampToDay(Collection $events, LocalDay $day): Collection
    {
        return $events
            ->map(fn (Event $event) => $event->isAllDay() ? $this->placeOnDay($event, $day) : $event)
            ->filter(fn (Event $event) => $day->overlaps($event->start, $event->end))
            ->values();
    }

    /**
     * Move an all-day event from the server's midnight to the tablet's.
     *
     * getAllEvents() can only place the dates on the server's clock, and the cached collection is
     * shared between tablets in different timezones. A copy is moved, so the cached model keeps its
     * server placement for the next tablet that asks.
     */
    private function placeOnDay(Event $event, LocalDay $day): Event
    {
        $serverTimezone = config('app.timezone');

        $placed = clone $event;
        $placed->start = $day->midnightOf($event->start->copy()->setTimezone($serverTimezone)->format('Y-m-d'));
        $placed->end = $day->midnightOf($event->end->copy()->setTimezone($serverTimezone)->format('Y-m-d'));

        return $placed;
    }

    /**
     * Book a room for a given duration. Handles all business logic.
     * If the connected account has write permissions, creates the event via API.
     * Otherwise, creates a custom event locally.
     * Throws exception if not allowed.
     */
    public function bookRoom(string $displayId, string $userId, string $summary, ?int $duration = null, ?Carbon $start = null, ?Carbon $end = null, ?string $description = null, array $attendees = []): Event
    {
        // Normalize summary: trim and replace empty with default
        $summary = trim($summary);
        if (empty($summary)) {
            $summary = __('Reserved');
        }

        // Validate duration if provided
        if ($duration !== null) {
            if (! is_int($duration) || $duration <= 0) {
                throw new Exception('Duration must be a positive integer greater than 0');
            }
            $start = now();
            $end = $start->copy()->addMinutes($duration);
        } else {
            // Validate that both start and end are provided
            if ($start === null || $end === null) {
                throw new Exception('Either duration or both start and end times must be provided');
            }
            // Validate that start is before end
            if (! $start->lt($end)) {
                throw new Exception('Start time must be before end time');
            }
        }

        // Check for any conflicting events (both custom and external)
        if ($this->hasConflictingEvents($displayId, $start, $end)) {
            throw new BookingConflict;
        }

        $display = Display::query()
            ->with(['calendar.outlookAccount', 'calendar.googleAccount', 'calendar.caldavAccount', 'calendar.room'])
            ->findOrFail($displayId);
        $calendar = $display->calendar;

        // Check if we have write permissions and can create via API
        if ($calendar) {
            $hasWritePermissions = false;
            $account = null;

            // Check Outlook account
            if ($calendar->outlook_account_id && $calendar->outlookAccount) {
                $account = $calendar->outlookAccount;
                $hasWritePermissions = $account->permission_type === PermissionType::WRITE;
            }
            // Check Google account
            elseif ($calendar->google_account_id && $calendar->googleAccount) {
                $account = $calendar->googleAccount;
                $hasWritePermissions = $account->permission_type === PermissionType::WRITE;
            }
            // Check CalDAV account
            elseif ($calendar->caldav_account_id && $calendar->caldavAccount) {
                $account = $calendar->caldavAccount;
                $hasWritePermissions = $account->permission_type === PermissionType::WRITE;
            }

            // If we have write permissions, create event via API
            if ($hasWritePermissions && $account) {
                try {
                    $externalEventId = null;

                    // Create event via Outlook API
                    if ($calendar->outlook_account_id) {
                        $eventData = $this->outlookService->createEvent(
                            $calendar->outlookAccount,
                            $calendar,
                            $summary,
                            $start,
                            $end,
                            $description,
                            $attendees
                        );
                        $externalEventId = $eventData['id'] ?? null;
                    }
                    // Create event via Google API
                    elseif ($calendar->google_account_id) {
                        $googleEvent = $this->googleService->createEvent(
                            $calendar->googleAccount,
                            $calendar,
                            $summary,
                            $start,
                            $end,
                            $description,
                            $attendees
                        );
                        $externalEventId = $googleEvent?->getId();
                    }
                    // Create event via CalDAV API
                    elseif ($calendar->caldav_account_id) {
                        $externalEventId = $this->caldavService->createEvent(
                            $calendar->caldavAccount,
                            $calendar->calendar_id,
                            $summary,
                            $start,
                            $end,
                            $description,
                            $attendees
                        );
                    }

                    // Validate that external event ID was returned
                    if (! is_string($externalEventId) || $externalEventId === '') {
                        throw new Exception('External event was created but no external ID was returned. Cannot track or cancel this event.');
                    }

                    // Clear cache to force refetch on next request
                    $this->clearEventsCache($display);

                    // Create a DB row to track this tablet booking (needed for isTabletBooking() and cancellation)
                    // calendar_id is set to mark as a tablet booking
                    $event = DB::transaction(function () use ($displayId, $userId, $calendar, $externalEventId, $start, $end, $summary, $description) {
                        return Event::create([
                            'display_id' => $displayId,
                            'user_id' => $userId,
                            'calendar_id' => $calendar->id,
                            'external_id' => $externalEventId,
                            'status' => EventStatus::CONFIRMED,
                            'source' => $calendar->google_account_id ? EventSource::GOOGLE : ($calendar->outlook_account_id ? EventSource::OUTLOOK : EventSource::CALDAV),
                            'start' => $start,
                            'end' => $end,
                            'summary' => $summary,
                            'description' => $description,
                            'timezone' => config('app.timezone', 'UTC'),
                        ]);
                    });

                    // No need to wait for Google to list the new event: the DB row above is merged
                    // into what the display shows (getAllEvents), whether Google returns it yet or not.

                    return $event;
                } catch (Exception $e) {
                    logger()->error('Failed to create external event or track it in database', [
                        'error' => $e->getMessage(),
                        'display_id' => $displayId,
                        'start' => $start->toIso8601String(),
                        'end' => $end->toIso8601String(),
                    ]);
                    throw $e;
                }
            }
        }

        // Fall back to creating a custom event (no write permissions)
        $fullDescription = $description;
        if (! empty($attendees)) {
            $attendeeList = implode(', ', $attendees);
            $fullDescription = $fullDescription
                ? $fullDescription."\n\nAttendees: ".$attendeeList
                : 'Attendees: '.$attendeeList;
        }

        return Event::create([
            'display_id' => $displayId,
            'user_id' => $userId,
            'status' => EventStatus::CONFIRMED,
            'source' => EventSource::CUSTOM,
            'start' => $start,
            'end' => $end,
            'summary' => $summary,
            'description' => $fullDescription,
            'timezone' => config('app.timezone', 'UTC'),
        ]);
    }

    /**
     * Cancel an event. DB events (custom / tablet bookings) are deleted or cancelled via API.
     * External events are deleted via API if write permission exists, otherwise hidden via Redis.
     */
    public function cancelEvent(string $eventId, string $displayId): void
    {
        $display = Display::query()
            ->with(['calendar.outlookAccount', 'calendar.googleAccount', 'calendar.caldavAccount', 'calendar.room', 'settings'])
            ->findOrFail($displayId);

        // Check cancel permission setting first
        $cancelPermission = DisplaySettings::getCancelPermission($display);
        if ($cancelPermission === 'none') {
            throw new Exception('Cancelling events is not allowed on this display');
        }

        // Try to find as a DB event (custom event or tablet booking)
        $event = Event::query()
            ->where('display_id', $displayId)
            ->find($eventId);

        if ($event) {
            if ($cancelPermission === 'tablet_only' && ! $event->isTabletBooking()) {
                throw new Exception('Only events booked via this tablet can be cancelled');
            }
            $this->cancelDbEvent($event, $display);

            return;
        }

        // External event (not in DB): $eventId is the external calendar ID
        if ($cancelPermission === 'tablet_only') {
            // External events are never tablet bookings
            throw new Exception('Only events booked via this tablet can be cancelled');
        }

        $this->assertExternalEventOnDisplay($display, $eventId);
        $this->cancelExternalEvent($eventId, $display);
    }

    /**
     * An id that is not in our events table goes to the provider as is, and the linked account
     * can usually reach far more than this room. Only act on ids the display itself shows.
     *
     * @throws Exception
     */
    private function assertExternalEventOnDisplay(Display $display, string $externalId): Event
    {
        // Whatever the tablet was just shown is in one of the two caches getEventsForDisplay
        // fills; only on a cold cache does this cost a provider read.
        $events = Cache::get($display->getEventsCacheKey())
            ?? Cache::get($display->getEventsCacheKey().':fallback')
            ?? $this->getAllEvents($display);

        $known = $events->first(
            fn ($event) => $event->id === $externalId || $event->external_id === $externalId
        );

        if (! $known) {
            throw new Exception('Event not found on this display', 404);
        }

        return $known;
    }

    /**
     * Check in to an event. DB events update the checked_in_at column.
     * External events store check-in state in Redis.
     */
    public function checkInToEvent(string $eventId, string $displayId): void
    {
        // Check DB first (custom events and tablet bookings)
        $event = Event::query()
            ->where('display_id', $displayId)
            ->find($eventId);

        if ($event) {
            if ($event->checked_in_at) {
                throw new Exception('Already checked in');
            }
            $event->checkIn();

            return;
        }

        // External event — store check-in state in Redis
        if ($this->getCheckInState($displayId, $eventId)) {
            throw new Exception('Already checked in');
        }

        $this->storeCheckInState($displayId, $eventId);

        // Invalidate cache so next fetch reflects the check-in
        $display = Display::find($displayId);
        if ($display) {
            $this->clearEventsCache($display);
        }
    }

    /**
     * Extend the end time of the current event by adding minutes.
     * Accepts new_end as an absolute UTC timestamp from the client.
     */
    public function extendEvent(string $eventId, string $displayId, Carbon $newEnd): void
    {
        $display = Display::query()
            ->with(['calendar.outlookAccount', 'calendar.googleAccount', 'calendar.caldavAccount', 'calendar.room', 'settings'])
            ->findOrFail($displayId);

        if (! DisplaySettings::isExtendEnabled($display)) {
            throw new Exception('Extending events is not allowed on this display', 403);
        }

        $event = Event::query()
            ->where('display_id', $displayId)
            ->find($eventId);

        if ($event) {
            $this->extendDbEvent($event, $display, $newEnd);

            return;
        }

        // External event (not in DB) — requires write permission
        $external = $this->assertExternalEventOnDisplay($display, $eventId);

        // An all-day event already runs to the end of the day; "extending" it would turn it into a
        // timed event in the organiser's calendar.
        if ($external->isAllDay()) {
            throw new Exception('All-day events cannot be extended', 422);
        }

        $this->extendExternalEvent($eventId, $display, $newEnd);
    }

    private function extendDbEvent(Event $event, Display $display, Carbon $newEnd): void
    {
        $calendar = $display->calendar;

        if ($event->external_id && $calendar) {
            $hasWritePermissions = false;

            if ($calendar->outlook_account_id && $calendar->outlookAccount) {
                $hasWritePermissions = $calendar->outlookAccount->permission_type === PermissionType::WRITE;
            } elseif ($calendar->google_account_id && $calendar->googleAccount) {
                $hasWritePermissions = $calendar->googleAccount->permission_type === PermissionType::WRITE;
            }

            if ($hasWritePermissions) {
                try {
                    if ($calendar->outlook_account_id) {
                        $this->outlookService->patchEventEndTime($calendar->outlookAccount, $calendar, $event->external_id, $newEnd);
                    } elseif ($calendar->google_account_id) {
                        $this->googleService->patchEventEndTime($calendar->googleAccount, $calendar, $event->external_id, $newEnd);
                    }
                } catch (Exception $e) {
                    logger()->warning('Failed to update DB event end time via API', [
                        'error' => $e->getMessage(),
                        'event_id' => $event->id,
                    ]);
                }
            }
        }

        $event->update(['end' => $newEnd]);
        $this->markEventExtended($display->id, [$event->id, $event->external_id], $newEnd);
        $this->clearEventsCache($display);
    }

    private function extendExternalEvent(string $externalId, Display $display, Carbon $newEnd): void
    {
        $calendar = $display->calendar;

        if (! $calendar) {
            throw new Exception('No calendar linked to this display', 400);
        }

        $hasWritePermissions = false;

        if ($calendar->outlook_account_id && $calendar->outlookAccount) {
            $hasWritePermissions = $calendar->outlookAccount->permission_type === PermissionType::WRITE;
        } elseif ($calendar->google_account_id && $calendar->googleAccount) {
            $hasWritePermissions = $calendar->googleAccount->permission_type === PermissionType::WRITE;
        }

        if (! $hasWritePermissions) {
            throw new Exception('Cannot extend this event: write permission is required', 403);
        }

        if ($calendar->outlook_account_id) {
            $this->outlookService->patchEventEndTime($calendar->outlookAccount, $calendar, $externalId, $newEnd);
        } elseif ($calendar->google_account_id) {
            $this->googleService->patchEventEndTime($calendar->googleAccount, $calendar, $externalId, $newEnd);
        }

        $this->markEventExtended($display->id, [$externalId], $newEnd);
        $this->clearEventsCache($display);
    }

    /**
     * Check if there are any conflicting events for a display in a given time range.
     */
    public function hasConflictingEvents(string $displayId, Carbon $start, Carbon $end): bool
    {
        $display = Display::findOrFail($displayId);

        // Use cached events if available to avoid redundant API calls during booking
        $events = $this->applyDisplayPolicies(
            Cache::get($display->getEventsCacheKey()) ?? $this->getAllEvents($display),
            $display,
        );

        return $events->contains(function ($event) use ($start, $end) {
            $eStart = $event->start;
            $eEnd = $event->end;

            return ($eStart >= $start && $eStart < $end)
                || ($eEnd > $start && $eEnd <= $end)
                || ($eStart < $start && $eEnd > $end);
        });
    }

    public function sanitizeOutlookEvent(array $outlookEvent): array
    {
        $summary = $this->cleanSubject($outlookEvent['subject']);

        $description = $this->cleanBody(
            Arr::has($outlookEvent, 'body') && is_array($outlookEvent['body']) ?
                $outlookEvent['body']['content'] :
                $outlookEvent['bodyPreview']
        );

        // Get location if available
        $location = $outlookEvent['location']['displayName'] ?? '';

        // Handle all-day event
        $isAllDay = $outlookEvent['isAllDay'] ?? false;

        // Extract date for all-day events, or dateTime for regular events.
        // With the Prefer: outlook.timezone="UTC" header, Outlook returns times as UTC
        // strings without a timezone suffix (e.g. "2026-05-05T07:00:00.0000000").
        // We strip any existing trailing Z or fractional seconds suffix, then add 'Z'
        // so Carbon always parses them unambiguously as UTC.
        if ($isAllDay) {
            $startDateStr = explode('T', $outlookEvent['start']['dateTime'])[0];
            $endDateStr = explode('T', $outlookEvent['end']['dateTime'])[0];
        } else {
            // Strip trailing Z if present, then re-add it to normalise the format
            $startDateStr = rtrim($outlookEvent['start']['dateTime'], 'Z').'Z';
            $endDateStr = rtrim($outlookEvent['end']['dateTime'], 'Z').'Z';
        }

        // Extract Teams join URL: prefer onlineMeeting.joinUrl (current), fall back to
        // deprecated onlineMeetingUrl, then regex extraction from the event body
        $joinUrl = $outlookEvent['onlineMeeting']['joinUrl']
            ?? $outlookEvent['onlineMeetingUrl']
            ?? $this->extractMeetingUrl($description);

        return [
            'id' => $outlookEvent['id'],
            'summary' => $summary,
            'location' => $location,
            'description' => $description,
            'join_url' => $joinUrl,
            'organizer_name' => $this->presentableOrganizerName(
                $outlookEvent['organizer']['emailAddress']['name'] ?? null,
                $outlookEvent['organizer']['emailAddress']['address'] ?? null,
            ),
            'start' => $startDateStr,
            'end' => $endDateStr,
            'timezone' => 'UTC',
            'isAllDay' => $isAllDay,
            // "free" is what someone picks for a reminder or an out-of-office note that should not
            // block anything; tentative, busy and away all do.
            'isFree' => ($outlookEvent['showAs'] ?? null) === 'free',
        ];
    }

    public function sanitizeGoogleEvent(GoogleEvent $googleEvent): array
    {
        $start = $googleEvent->getStart();
        $end = $googleEvent->getEnd();

        // Handle all-day event - Google Calendar uses 'date' field for all-day events
        $isAllDay = $start->getDate() !== null;

        $description = $googleEvent->getDescription();
        $joinUrl = $googleEvent->getHangoutLink() ?? $this->extractMeetingUrl($description);

        return [
            'id' => $googleEvent->getId(),
            'summary' => $this->cleanSubject($googleEvent->getSummary()),
            'location' => $googleEvent->getLocation(),
            'description' => $description,
            'join_url' => $joinUrl,
            'organizer_name' => $this->googleOrganizerName($googleEvent),
            'start' => $isAllDay ? $start->getDate() : $start->getDateTime(),
            'end' => $isAllDay ? $end->getDate() : $end->getDateTime(),
            'timezone' => $start->getTimeZone() ?? $end->getTimeZone() ?? 'UTC',
            'isAllDay' => $isAllDay,
            // Google's "Show as available": the event is on the calendar but does not block it.
            'isFree' => $googleEvent->getTransparency() === 'transparent',
        ];
    }

    /**
     * The name to show for whoever booked a Google event.
     *
     * Google only fills `organizer.displayName` for named calendars, so for a person it is
     * usually empty and the raw address ends up on the wall. The name is generally there,
     * just somewhere else: on the creator, or on the organizer's own attendee entry. Only
     * when all three come up empty is the address used, shortened to its local part and
     * tidied up, because "admin@example.com" across a room display reads as a bug.
     */
    private function googleOrganizerName(GoogleEvent $googleEvent): ?string
    {
        $organizer = $googleEvent->getOrganizer();
        $email = $organizer?->getEmail();

        $candidates = [
            $organizer?->getDisplayName(),
            $googleEvent->getCreator()?->getDisplayName(),
        ];

        foreach ($googleEvent->getAttendees() ?? [] as $attendee) {
            if ($attendee->getOrganizer() || ($email && $attendee->getEmail() === $email)) {
                $candidates[] = $attendee->getDisplayName();
            }
        }

        foreach ($candidates as $candidate) {
            if (filled($candidate)) {
                return $this->presentableOrganizerName($candidate, $email);
            }
        }

        return $this->nameFromEmail($email);
    }

    /**
     * A provider's organiser name, or the address made presentable when that is all it is.
     *
     * Microsoft fills `name` with the address itself for organisers outside the tenant, and
     * Google sometimes does the same, so "has a name" is not the same as "is a name".
     */
    private function presentableOrganizerName(?string $name, ?string $email = null): ?string
    {
        if (filled($name) && ! str_contains($name, '@')) {
            return trim($name);
        }

        return $this->nameFromEmail(filled($name) ? $name : $email);
    }

    /**
     * Turn an address into something presentable: "jan.de.vries@example.com" -> "Jan de Vries".
     *
     * A guess, deliberately a conservative one. Separators become spaces and the parts are
     * capitalised; anything that is not recognisably a name (no letters, or a local part that
     * is mostly digits) is left alone rather than dressed up as one.
     */
    private function nameFromEmail(?string $email): ?string
    {
        if (blank($email) || ! str_contains($email, '@')) {
            return $email;
        }

        $local = Str::before($email, '@');

        if (! preg_match('/[a-z]/i', $local) || preg_match('/^\d/', $local)) {
            return $email;
        }

        $words = preg_split('/[._\-+]+/', $local, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($words === []) {
            return $email;
        }

        // Dutch and German name particles stay lowercase: "Jan de Vries", not "Jan De Vries".
        $particles = ['de', 'den', 'der', 'van', 'von', 'het', 'ten', 'ter', 'te', 'op'];

        return collect($words)
            ->map(fn (string $word, int $i) => $i > 0 && in_array(mb_strtolower($word), $particles, true)
                ? mb_strtolower($word)
                : Str::ucfirst(mb_strtolower($word)))
            ->implode(' ');
    }

    public function sanitizeCalDAVEvent(array $caldavEvent): array
    {
        $description = $this->cleanBody($caldavEvent['description']);
        $joinUrl = $this->extractMeetingUrl($caldavEvent['location'] ?? '')
            ?? $this->extractMeetingUrl($description);

        return [
            'id' => $caldavEvent['id'],
            'summary' => $this->cleanSubject($caldavEvent['summary']),
            'location' => $caldavEvent['location'],
            'description' => $description,
            'join_url' => $joinUrl,
            'organizer_name' => $this->presentableOrganizerName($caldavEvent['organizer_name'] ?? null),
            'start' => $caldavEvent['start'],
            'end' => $caldavEvent['end'],
            'timezone' => $caldavEvent['timezone'],
            'isAllDay' => $caldavEvent['isAllDay'],
            'isFree' => $caldavEvent['isFree'] ?? false,
        ];
    }

    /**
     * Fetch all events for a display without writing external events to the database.
     * External events from Google/Outlook/CalDAV are returned as transient (unsaved) models.
     * Only custom events and tablet bookings are persisted in the database.
     *
     * @throws Exception
     */
    /**
     * A short fingerprint of the credentials the calendar is read with. Part of the key that
     * remembers a failed read, so reconnecting the account in the portal (which stores a new token
     * or password) is tried at once instead of answering the old failure for up to a minute.
     */
    private static function credentialFingerprint(?Calendar $calendar): string
    {
        $account = $calendar?->googleAccount ?? $calendar?->outlookAccount ?? $calendar?->caldavAccount;
        if ($account === null) {
            return 'none';
        }

        $secret = $account->getRawOriginal('token') ?? $account->getRawOriginal('password') ?? '';

        return substr(hash('sha256', $account->getKey().'|'.$secret), 0, 16);
    }

    /**
     * The meetings from the display's calendar provider.
     *
     * @throws CalendarUnavailable when the provider cannot be read
     */
    private function fetchExternalEvents(?Calendar $calendar, Display $display, Carbon $start, Carbon $end): Collection
    {
        $rawExternal = collect();
        if ($calendar?->google_account_id) {
            $rawExternal = $rawExternal->concat(
                $this->fetchGoogleEvents($calendar, $display, $start, $end)
                    ->map(fn ($e) => $e + ['source' => EventSource::GOOGLE])
            );
        }
        if ($calendar?->outlook_account_id) {
            $rawExternal = $rawExternal->concat(
                $this->fetchOutlookEvents($calendar, $display, $start, $end)
                    ->map(fn ($e) => $e + ['source' => EventSource::OUTLOOK])
            );
        }
        if ($calendar?->caldav_account_id) {
            $rawExternal = $rawExternal->concat(
                $this->fetchCalDAVEvents($calendar, $display, $start, $end)
                    ->map(fn ($e) => $e + ['source' => EventSource::CALDAV])
            );
        }

        return $rawExternal;
    }

    private function getAllEvents(Display $display, ?Carbon $start = null, ?Carbon $end = null): Collection
    {
        // This is the range asked of the calendar providers, not what a client gets back: callers
        // narrow the result to their own day (see getEventsForDisplay). Staying a day either side
        // keeps bookings near a far-offset display's local midnight inside the request, and lets
        // one cached collection serve tablets in different timezones.
        //
        // Widening this window is only safe because of that narrowing. When it was widened without
        // it (v1.8.1) the tablet's status screen picked the first event after "now", so tomorrow's
        // first booking showed up as "Next" with just a time and read as if it were today — the
        // reason it was reverted on dev. Every status response now goes through clampToDay(), and a
        // client that does not state its timezone is clamped to the server's day, so that cannot
        // happen again.
        $start = $start ?? now()->subDay()->startOfDay();
        $end = $end ?? now()->addDay()->endOfDay();

        $calendar = $display->calendar()
            ->with(['googleAccount', 'outlookAccount', 'caldavAccount', 'room'])
            ->first();

        logger()->debug('getAllEvents: starting fetch', [
            'display_id' => $display->id,
            'display_name' => $display->name ?? null,
            'start' => $start->toIso8601String(),
            'end' => $end->toIso8601String(),
            'calendar_id_db' => $calendar?->id,
            'calendar_type' => $calendar ? ($calendar->google_account_id ? 'google' : ($calendar->outlook_account_id ? 'outlook' : ($calendar->caldav_account_id ? 'caldav' : 'unknown'))) : null,
            'calendar_resource_id' => $calendar?->calendar_id,
            'is_room' => $calendar?->room ? true : false,
        ]);

        // A failed read is not cached as an empty day, but it is remembered briefly: a tablet, a
        // board and the cache warmer asking within the same minute make one provider call, not one
        // each (and not one token refresh attempt each).
        $unavailableKey = $display->getEventsCacheKey().':unavailable:'.self::credentialFingerprint($calendar);
        if (Cache::has($unavailableKey)) {
            throw CalendarUnavailable::recently();
        }

        try {
            $rawExternal = $this->fetchExternalEvents($calendar, $display, $start, $end);
        } catch (CalendarUnavailable $e) {
            Cache::put($unavailableKey, true, now()->addSeconds(self::UNAVAILABLE_SECONDS));

            throw $e;
        }
        logger()->debug('getAllEvents: raw external events fetched', [
            'display_id' => $display->id,
            'raw_count' => $rawExternal->count(),
            'all_day' => $rawExternal->filter(fn ($e) => $e['isAllDay'])->count(),
            'free_filtered' => $rawExternal->filter(fn ($e) => $e['isFree'] ?? false)->count(),
        ]);

        // Load persisted DB events: custom events and tablet bookings only
        $dbEvents = Event::query()
            ->where('display_id', $display->id)
            ->where(function ($q) {
                $q->where('source', EventSource::CUSTOM)
                    ->orWhereNotNull('calendar_id');
            })
            ->where('start', '<', $end)
            ->where('end', '>', $start)
            ->where('status', '!=', EventStatus::CANCELLED)
            ->orderBy('start')
            ->get();

        // Build lookup maps so external events can be matched to their DB tablet booking.
        // For admin_consent the external_id stored in DB equals the calendar event ID (exact match).
        // For user_account rooms the stored external_id is the user's calendar event ID while the
        // room's calendarview returns a different ID — fall back to matching by start-time minute.
        $tabletById = $dbEvents->whereNotNull('external_id')->keyBy('external_id');
        $tabletByStart = $dbEvents
            ->filter(fn ($e) => $e->calendar_id !== null)
            ->keyBy(fn ($e) => Carbon::parse($e->start)->utc()->format('Y-m-d H:i'));

        $checkInEnabled = $display->isCheckInEnabled();
        $gracePeriod = $checkInEnabled ? $display->getCheckInGracePeriod() : 0;

        // Build transient Event models from external API data.
        // When an external event matches a DB tablet booking, the DB record's identity (id,
        // calendar_id, external_id) is used so that cancel / extend / check-in operations
        // route to the correct DB row and use the correct external calendar event ID.
        $matchedTabletIds = [];

        // What blocks the room is the provider's own free/busy flag, not the shape of the event: an
        // event marked "free" is a note on the calendar, whether it lasts an hour or a day. All-day
        // events are always kept here, also on displays that ignore them, so the cached collection
        // stays the same for every setting; see applyDisplayPolicies().
        $externalModels = $rawExternal
            ->reject(fn ($e) => $e['isFree'] ?? false)
            ->filter(fn ($e) => ! $this->isEventReleased($display->id, $e['id']))
            ->map(function ($ext) use ($display, $checkInEnabled, $gracePeriod, $tabletById, $tabletByStart, &$matchedTabletIds) {
                $isAllDay = (bool) $ext['isAllDay'];

                if ($isAllDay) {
                    // Dates, not instants. Placed on the server's midnight for now; clampToDay()
                    // moves them to the asking tablet's midnight.
                    $eventStart = $this->serverMidnightOf($ext['start']);
                    $eventEnd = $this->serverMidnightOf($ext['end']);
                } else {
                    $eventStart = Carbon::parse($ext['start'])->utc();
                    $eventEnd = Carbon::parse($ext['end'])->utc();
                }

                $tabletBooking = $tabletById[$ext['id']]
                    ?? $tabletByStart[$eventStart->format('Y-m-d H:i')]
                    ?? null;

                if ($tabletBooking) {
                    $matchedTabletIds[$tabletBooking->id] = true;
                }

                // An event extended moments ago can still come back from the provider with its
                // old end time. Prefer the end we know we wrote, so the tablet shows the new
                // time on its very next refresh instead of after the provider catches up.
                $extendedEnd = $this->getExtendedEnd($display->id, $ext['id'], $tabletBooking?->id);
                if ($extendedEnd && $extendedEnd->gt($eventEnd)) {
                    $eventEnd = $extendedEnd;
                }

                // Grace-period check only applies to pure external events; tablet bookings
                // are handled by processExpiredCheckIns() before we get here. All-day events are
                // never released: nobody checks in at midnight, so they would always expire.
                if (! $tabletBooking) {
                    $checkedInAt = $this->getCheckInState($display->id, $ext['id']);
                    if ($checkInEnabled && ! $isAllDay && ! $checkedInAt && $eventStart->lt(now()->subMinutes($gracePeriod))) {
                        $this->markEventReleased($display->id, $ext['id'], $eventEnd);

                        return null;
                    }
                } else {
                    $checkedInAt = $tabletBooking->checked_in_at
                        ?? $this->getCheckInState($display->id, $tabletBooking->id);
                }

                $event = new Event;
                if ($tabletBooking) {
                    // Use DB record's identity so operations (cancel, extend, check-in) find it.
                    $event->id = $tabletBooking->id;
                    $event->calendar_id = $tabletBooking->calendar_id;
                    $event->external_id = $tabletBooking->external_id;
                } else {
                    $event->id = $ext['id'];
                    $event->calendar_id = null;
                    $event->external_id = $ext['id'];
                }
                $event->display_id = $display->id;
                $event->user_id = $tabletBooking?->user_id ?? $display->user_id;
                $event->source = $ext['source'];
                $event->status = EventStatus::CONFIRMED;
                $event->summary = $ext['summary'];
                $event->description = $this->truncateDescription($ext['description'] ?? null);
                $event->location = $ext['location'] ?? null;
                $event->join_url = isset($ext['join_url']) ? substr($ext['join_url'], 0, 1000) : null;
                $event->start = $eventStart;
                $event->end = $eventEnd;
                $event->timezone = $ext['timezone'];
                $event->checked_in_at = $checkedInAt;
                $event->organizer_name = $ext['organizer_name'] ?? null;
                $event->is_all_day = $isAllDay;

                return $event;
            })
            ->filter();

        // Include only DB events that were not already represented by an external calendar event.
        $unmatchedDbEvents = $dbEvents->filter(fn ($e) => ! isset($matchedTabletIds[$e->id]));

        return $externalModels->concat($unmatchedDbEvents)->sortBy('start')->values();
    }

    /**
     * Cancel a DB event (custom event or tablet booking).
     */
    private function cancelDbEvent(Event $event, Display $display): void
    {
        $calendar = $display->calendar;

        if ($event->external_id && $calendar) {
            $hasWritePermissions = false;

            if ($calendar->outlook_account_id && $calendar->outlookAccount) {
                $hasWritePermissions = $calendar->outlookAccount->permission_type === PermissionType::WRITE;
            } elseif ($calendar->google_account_id && $calendar->googleAccount) {
                $hasWritePermissions = $calendar->googleAccount->permission_type === PermissionType::WRITE;
            } elseif ($calendar->caldav_account_id && $calendar->caldavAccount) {
                $hasWritePermissions = $calendar->caldavAccount->permission_type === PermissionType::WRITE;
            }

            if ($hasWritePermissions) {
                try {
                    if ($calendar->outlook_account_id) {
                        $this->outlookService->deleteEvent($calendar->outlookAccount, $calendar, $event->external_id);
                    } elseif ($calendar->google_account_id) {
                        $this->googleService->deleteEvent($calendar->googleAccount, $calendar, $event->external_id);
                    } elseif ($calendar->caldav_account_id) {
                        $this->caldavService->deleteEvent($calendar->caldavAccount, $calendar->calendar_id, $event->external_id);
                    }

                    // A provider can keep listing a deleted event for a moment (Google does). Hide it
                    // instead of waiting for that to pass: once the row below is cancelled it no longer
                    // matches, and would otherwise come back as an ordinary external event.
                    $this->markEventReleased($display->id, $event->external_id, Carbon::parse($event->end));
                    $this->clearEventsCache($display);

                    $event->update(['status' => EventStatus::CANCELLED]);

                    return;
                } catch (Exception $e) {
                    logger()->warning('Failed to delete event via API, marking as cancelled', [
                        'error' => $e->getMessage(),
                        'event_id' => $event->id,
                    ]);
                }
            }
        }

        if ($event->isCustomEvent()) {
            $event->delete();
            $this->clearEventsCache($display);

            return;
        }

        $event->update(['status' => EventStatus::CANCELLED]);
        $this->clearEventsCache($display);
    }

    /**
     * Cancel an external event that is not in the database.
     * Deletes via API if write permission exists, otherwise hides via Redis.
     */
    private function cancelExternalEvent(string $externalId, Display $display): void
    {
        $calendar = $display->calendar;

        if ($calendar) {
            $hasWritePermissions = false;

            if ($calendar->outlook_account_id && $calendar->outlookAccount) {
                $hasWritePermissions = $calendar->outlookAccount->permission_type === PermissionType::WRITE;
            } elseif ($calendar->google_account_id && $calendar->googleAccount) {
                $hasWritePermissions = $calendar->googleAccount->permission_type === PermissionType::WRITE;
            } elseif ($calendar->caldav_account_id && $calendar->caldavAccount) {
                $hasWritePermissions = $calendar->caldavAccount->permission_type === PermissionType::WRITE;
            }

            if ($hasWritePermissions) {
                try {
                    if ($calendar->outlook_account_id) {
                        $this->outlookService->deleteEvent($calendar->outlookAccount, $calendar, $externalId);
                    } elseif ($calendar->google_account_id) {
                        $this->googleService->deleteEvent($calendar->googleAccount, $calendar, $externalId);
                    } elseif ($calendar->caldav_account_id) {
                        $this->caldavService->deleteEvent($calendar->caldavAccount, $calendar->calendar_id, $externalId);
                    }

                    // The provider can keep listing it for a moment after the delete; hide it meanwhile.
                    $this->markEventReleased($display->id, $externalId);
                    $this->clearEventsCache($display);

                    return;
                } catch (Exception $e) {
                    logger()->warning('Failed to delete external event via API', [
                        'error' => $e->getMessage(),
                        'external_id' => $externalId,
                        'display_id' => $display->id,
                    ]);
                }
            }
        }

        // No write permission or API deletion failed: hide event from display via Redis
        $this->markEventReleased($display->id, $externalId);
        $this->clearEventsCache($display);
    }

    /**
     * @throws Exception
     */
    private function fetchOutlookEvents(Calendar $calendar, Display $display, ?Carbon $start = null, ?Carbon $end = null): Collection
    {
        $start = $start ?? $display->getStartTime();
        $end = $end ?? $display->getEndTime();
        $events = [];

        $outlookAccount = $calendar->outlookAccount;
        logger()->debug('fetchOutlookEvents: starting', [
            'display_id' => $display->id,
            'calendar_resource_id' => $calendar->calendar_id,
            'is_room' => $calendar->room ? true : false,
            'outlook_account_id' => $outlookAccount?->id,
            'outlook_account_email' => $outlookAccount?->email,
            'token_expires_at' => $outlookAccount?->token_expires_at?->toIso8601String(),
            'token_expired' => $outlookAccount ? now()->gt($outlookAccount->token_expires_at) : null,
            'account_status' => $outlookAccount?->status,
            'booking_method' => $outlookAccount?->booking_method?->value,
            'start' => $start->toIso8601String(),
            'end' => $end->toIso8601String(),
        ]);

        try {
            if ($calendar->room) {
                $useAppOnlyToken = $outlookAccount->booking_method === OutlookBookingMethod::ADMIN_CONSENT;

                $events = $this->outlookService->fetchEventsByUser(
                    outlookAccount: $calendar->outlookAccount,
                    emailAddress: $calendar->calendar_id,
                    startDateTime: $start,
                    endDateTime: $end,
                    useAppOnlyToken: $useAppOnlyToken,
                );
            } else {
                // Non-room calendar: fetch from the user's own named calendar.
                $events = $this->outlookService->fetchEventsByCalendar(
                    outlookAccount: $calendar->outlookAccount,
                    calendarId: $calendar->calendar_id,
                    startDateTime: $start,
                    endDateTime: $end,
                );
            }
        } catch (Exception $e) {
            logger()->warning('Failed to fetch Outlook events', [
                'outlook_account_id' => $outlookAccount?->id,
                'calendar_id' => $calendar->calendar_id,
                'display_id' => $display->id,
                'booking_method' => $outlookAccount?->booking_method?->value,
                'error' => $e->getMessage(),
            ]);

            throw CalendarUnavailable::because($e);
        }

        logger()->debug('fetchOutlookEvents: raw events from API', [
            'display_id' => $display->id,
            'count' => count($events),
            'first_event_summary' => count($events) > 0 ? ($events[0]['subject'] ?? 'no subject') : null,
        ]);

        return collect($events)->map(fn ($e) => $this->sanitizeOutlookEvent($e));
    }

    /**
     * @throws Exception
     */
    private function fetchGoogleEvents(Calendar $calendar, Display $display, ?Carbon $start = null, ?Carbon $end = null): Collection
    {
        try {
            $events = $this->googleService->fetchEvents(
                googleAccount: $calendar->googleAccount,
                calendarId: $calendar->calendar_id,
                startDateTime: $start ?? $display->getStartTime(),
                endDateTime: $end ?? $display->getEndTime(),
            );
        } catch (Exception $e) {
            logger()->warning('Failed to fetch Google events', [
                'google_account_id' => $calendar->googleAccount->id,
                'display_id' => $display->id,
                'error' => $e->getMessage(),
            ]);

            throw CalendarUnavailable::because($e);
        }

        // Get room email if this calendar has a room
        $roomEmail = $calendar->room?->email_address;

        // Filter out cancelled events and events where the room declined as attendee
        return collect($events)
            ->filter(function ($event) use ($roomEmail) {
                // Filter out cancelled events
                if ($event->getStatus() === 'cancelled') {
                    return false;
                }

                // If this calendar has a room, check if the room declined the event
                if ($roomEmail && $event->getAttendees()) {
                    foreach ($event->getAttendees() as $attendee) {
                        // Check if this attendee is the room and if it declined
                        if (strtolower($attendee->getEmail()) === strtolower($roomEmail)) {
                            $responseStatus = $attendee->getResponseStatus();
                            // Filter out events where the room declined
                            if ($responseStatus === 'declined') {
                                return false;
                            }
                        }
                    }
                }

                return true;
            })
            ->map(fn ($e) => $this->sanitizeGoogleEvent($e));
    }

    /**
     * @throws Exception
     */
    private function fetchCalDAVEvents(Calendar $calendar, Display $display, ?Carbon $start = null, ?Carbon $end = null): Collection
    {
        try {
            $events = $this->caldavService->fetchEvents(
                caldavAccount: $calendar->caldavAccount,
                calendarId: $calendar->calendar_id,
                startDateTime: $start ?? $display->getStartTime(),
                endDateTime: $end ?? $display->getEndTime(),
            );
        } catch (Exception $e) {
            throw CalendarUnavailable::because($e);
        }

        return collect($events)->map(fn ($e) => $this->sanitizeCalDAVEvent($e));
    }

    private function extractMeetingUrl(?string $text): ?string
    {
        if (! $text) {
            return null;
        }

        // Decode HTML entities so &amp; becomes & before matching URLs
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $patterns = [
            // Microsoft Teams
            'https://teams\.microsoft\.com/l/meetup-join/[^\s<>"\']+',
            // Microsoft Teams (short link / webinar)
            'https://teams\.live\.com/meet/[^\s<>"\']+',
            // Zoom
            'https://[a-z0-9]+\.zoom\.us/j/[^\s<>"\']+',
            // Google Meet
            'https://meet\.google\.com/[a-z\-]+',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match('#'.$pattern.'#i', $text, $matches)) {
                return rtrim($matches[0], '.,;)');
            }
        }

        return null;
    }

    private function cleanSubject(?string $subject): string
    {
        $subject ??= '';

        return trim($subject);
    }

    private function cleanBody(?string $body): string
    {
        $body ??= '';
        $body = str_replace("\r", "\n", $body);

        return str_replace("\n", ' ', $body);
    }

    /**
     * Safely truncate description to prevent database errors.
     * MEDIUMTEXT can hold up to 16MB, but we'll limit to 10MB for safety.
     */
    private function truncateDescription(?string $description): string
    {
        if ($description === null || $description === '') {
            return '';
        }

        $maxLength = 10 * 1024 * 1024; // 10MB in bytes

        if (strlen($description) > $maxLength) {
            return substr($description, 0, $maxLength - 3).'...';
        }

        return $description;
    }

    /**
     * Get the stored check-in time for an external event from Redis.
     */
    private function getCheckInState(string $displayId, string $externalId): ?Carbon
    {
        $value = Cache::get("checkin:{$displayId}:{$externalId}");

        return $value ? Carbon::parse($value) : null;
    }

    /**
     * Store check-in time for an external event in Redis (24h TTL).
     */
    private function storeCheckInState(string $displayId, string $externalId): void
    {
        Cache::put("checkin:{$displayId}:{$externalId}", now()->toIso8601String(), now()->addDay());
    }

    /**
     * Check whether an external event has been released (hidden) via Redis.
     */
    private function isEventReleased(string $displayId, string $externalId): bool
    {
        return Cache::has("released:{$displayId}:{$externalId}");
    }

    /**
     * Mark an external event as released (hidden from display) via Redis.
     */
    private function markEventReleased(string $displayId, string $externalId, ?Carbon $eventEnd = null): void
    {
        // Keep the released flag until the event has ended + 1 hour buffer
        $ttl = $eventEnd ? max(0, $eventEnd->timestamp - now()->timestamp) + 3600 : 86400;
        Cache::put("released:{$displayId}:{$externalId}", true, $ttl);
    }

    /**
     * Remember the end time we just wrote for an extended event.
     *
     * Clearing the events cache alone is not enough: Microsoft Graph and Google Calendar are
     * eventually consistent, so the re-fetch that happens milliseconds later can still return
     * the old end time — and that stale value would then be cached again for the full TTL.
     * Keyed by every identifier the event can surface under (DB row id and external id),
     * because tablet bookings are matched back to their external copy by either.
     */
    private function markEventExtended(string $displayId, array $eventKeys, Carbon $newEnd): void
    {
        foreach (array_filter($eventKeys) as $key) {
            Cache::put("extended:{$displayId}:{$key}", $newEnd->toIso8601String(), now()->addMinutes(2));
        }
    }

    /**
     * Get the end time of a just-extended event, if it was extended within the last 2 minutes.
     */
    private function getExtendedEnd(string $displayId, ?string ...$eventKeys): ?Carbon
    {
        foreach (array_filter($eventKeys) as $key) {
            $value = Cache::get("extended:{$displayId}:{$key}");

            if ($value) {
                return Carbon::parse($value);
            }
        }

        return null;
    }

    /**
     * A calendar told us (by webhook) that a display's events changed: refetch them after the
     * response has gone out, instead of emptying the cache.
     *
     * Emptying it made the next tablet to poll do the calendar call inside its own request, which
     * is where the multi-second requests came from. Now the tablet keeps getting the events it
     * had until the new ones are in, and nobody waits on the calendar.
     *
     * Notifications come in bursts (one change often sends several, and one webhook can carry
     * many for the same room), so a refresh that is already waiting to run absorbs the rest. The
     * flag is dropped as the refresh starts, so a change that lands while it is fetching still
     * gets a refresh of its own.
     */
    public function refreshAfterWebhook(Display $display): void
    {
        if (! config('services.events.cache_enabled')) {
            return;
        }

        $pendingKey = $display->getEventsCacheKey().':refresh-pending';

        // add() only succeeds for the first caller; the TTL frees the flag if a refresh never runs.
        if (! Cache::add($pendingKey, true, 60)) {
            return;
        }

        $displayId = $display->id;

        defer(function () use ($displayId, $pendingKey) {
            Cache::forget($pendingKey);

            $display = Display::query()
                ->withCount(['eventSubscriptions' => function ($query) {
                    $query->where('subscription_id', 'not like', 'pending_%');
                }])
                ->find($displayId);

            if (! $display) {
                return;
            }

            // The same key and lifetime getEventsForDisplay() reads and writes.
            $subscribed = $display->event_subscriptions_count > 0;

            // A booking or cancellation that clears the cache while this is fetching must win:
            // what this fetched was read before that change and would otherwise put it back.
            $generation = Cache::get($this->cacheGenerationKey($display));

            try {
                $events = $this->getAllEvents($display);

                if (Cache::get($this->cacheGenerationKey($display)) !== $generation) {
                    return;
                }

                Cache::put(
                    $subscribed ? $display->getEventsCacheKey() : $display->getEventsCacheKey().':fallback',
                    $events,
                    $this->jitteredCacheTtl($subscribed ? 15 : 2)
                );
            } catch (\Throwable $e) {
                // Rather an empty cache, and a tablet fetching for itself, than stale events
                // that could sit there for the full TTL. A calendar that cannot be read is the
                // customer's to reconnect (the portal says so), so that is not reported.
                if (! $e instanceof CalendarUnavailable) {
                    report($e);
                }
                $this->clearEventsCache($display);
            }
        });
    }

    /**
     * Clear all event cache entries for a display (both webhook-backed and fallback).
     */
    private function clearEventsCache(Display $display): void
    {
        Cache::put($this->cacheGenerationKey($display), (string) Str::uuid(), now()->addHour());
        Cache::forget($display->getEventsCacheKey());
        Cache::forget($display->getEventsCacheKey().':fallback');
    }

    /**
     * Changes each time the display's event cache is cleared, so a refresh that was already
     * fetching can tell that what it read is older than the clear.
     */
    private function cacheGenerationKey(Display $display): string
    {
        return $display->getEventsCacheKey().':generation';
    }

    /**
     * Release DB events (custom and tablet bookings) whose check-in grace period has expired.
     * External events' expiry is handled inline in getAllEvents().
     */
    private function processExpiredCheckIns(Display $display): void
    {
        if (! $display->isCheckInEnabled()) {
            return;
        }

        $gracePeriod = $display->getCheckInGracePeriod();

        // Only handle DB-persisted events (custom events and tablet bookings)
        $events = Event::query()
            ->select('id')
            ->where('display_id', $display->id)
            ->where(function ($q) {
                $q->where('source', EventSource::CUSTOM)
                    ->orWhereNotNull('calendar_id');
            })
            ->whereNull('checked_in_at')
            ->where('start', '<', now()->subMinutes($gracePeriod))
            ->where('status', '!=', EventStatus::CANCELLED)
            ->get();

        if ($events->isNotEmpty()) {
            $events->each->update(['status' => EventStatus::CANCELLED]);
        }
    }
}
