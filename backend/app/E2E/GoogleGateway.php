<?php

namespace App\E2E;

use App\Models\Display;
use App\Services\GoogleService;
use Illuminate\Support\Carbon;
use Google\Service\Calendar;
use Google\Service\Calendar\Event as GoogleEvent;
use Google\Service\Calendar\EventAttendee;
use Google\Service\Calendar\EventDateTime;
use Google\Service\Exception;

/** Meetings organised by the display's Google account on its primary calendar, with the room invited. */
class GoogleGateway implements ProviderGateway
{
    public function __construct(private GoogleService $google) {}

    public function create(Display $display, string $title, Carbon $start, Carbon $end, bool $allDay = false): string
    {
        $calendar = $display->calendar;

        if (! $allDay) {
            return $this->google->createEvent($calendar->googleAccount, $calendar, $title, $start, $end)->getId();
        }

        $event = new GoogleEvent;
        $event->setSummary($title);
        $event->setStart(new EventDateTime(['date' => $start->toDateString()]));
        $event->setEnd(new EventDateTime(['date' => $end->toDateString()]));
        $event->setAttendees([new EventAttendee(['email' => $calendar->calendar_id, 'resource' => true])]);

        return $this->service($display)->events->insert('primary', $event, ['sendUpdates' => 'none'])->getId();
    }

    public function get(Display $display, string $eventId): ?array
    {
        try {
            $event = $this->service($display)->events->get('primary', $eventId);
        } catch (Exception $e) {
            if (in_array($e->getCode(), [404, 410], true)) {
                return null;
            }
            throw $e;
        }

        return $event->getStatus() === 'cancelled' ? null : $this->normalise($event);
    }

    public function update(Display $display, string $eventId, ?string $title, ?Carbon $start, ?Carbon $end): void
    {
        $patch = new GoogleEvent;
        if ($title !== null) {
            $patch->setSummary($title);
        }
        if ($start !== null) {
            $patch->setStart(new EventDateTime(['dateTime' => $start->toRfc3339String()]));
        }
        if ($end !== null) {
            $patch->setEnd(new EventDateTime(['dateTime' => $end->toRfc3339String()]));
        }

        $this->service($display)->events->patch('primary', $eventId, $patch, ['sendUpdates' => 'none']);
    }

    public function delete(Display $display, string $eventId): void
    {
        $this->service($display)->events->delete('primary', $eventId, ['sendUpdates' => 'none']);
    }

    public function list(Display $display, Carbon $from, Carbon $to): array
    {
        $calendar = $display->calendar;

        return array_map(
            fn (GoogleEvent $e) => $this->normalise($e),
            $this->google->fetchEvents($calendar->googleAccount, $calendar->calendar_id, $from, $to),
        );
    }

    public function listOwn(Display $display, Carbon $from, Carbon $to): array
    {
        $items = $this->service($display)->events->listEvents('primary', [
            'timeMin' => $from->toRfc3339String(),
            'timeMax' => $to->toRfc3339String(),
            'singleEvents' => true,
            'maxResults' => 250,
            'q' => E2EGuard::PREFIX,
        ])->getItems();

        return array_map(fn (GoogleEvent $e) => $this->normalise($e), $items);
    }

    private function service(Display $display): Calendar
    {
        return $this->google->calendarServiceFor($display->calendar->googleAccount);
    }

    private function normalise(GoogleEvent $event): array
    {
        $allDay = $event->getStart()?->getDate() !== null;

        return [
            'id' => $event->getId(),
            'title' => (string) $event->getSummary(),
            'start' => $allDay ? $event->getStart()->getDate() : Carbon::parse($event->getStart()->getDateTime())->toIso8601String(),
            'end' => $allDay ? $event->getEnd()->getDate() : Carbon::parse($event->getEnd()->getDateTime())->toIso8601String(),
            'allDay' => $allDay,
        ];
    }
}
