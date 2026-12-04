<?php

namespace App\E2E;

use App\Enums\OutlookBookingMethod;
use App\Models\Display;
use App\Services\OutlookService;
use Illuminate\Support\Carbon;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/** Meetings organised by the display's Microsoft account in its own calendar, with the room as a resource. */
class OutlookGateway implements ProviderGateway
{
    private const GRAPH = 'https://graph.microsoft.com/v1.0';

    private const SELECT = 'id,subject,start,end,isAllDay,isCancelled';

    public function __construct(private OutlookService $outlook) {}

    public function create(Display $display, string $title, Carbon $start, Carbon $end, bool $allDay = false): string
    {
        $calendar = $display->calendar;

        if (! $allDay) {
            return $this->outlook->createEvent($calendar->outlookAccount, $calendar, $title, $start, $end)['id'];
        }

        $tz = $start->timezone->getName();

        return $this->http($display)->post(self::GRAPH.'/me/calendar/events', [
            'subject' => $title,
            'isAllDay' => true,
            'start' => ['dateTime' => $start->copy()->startOfDay()->format('Y-m-d\TH:i:s'), 'timeZone' => $tz],
            'end' => ['dateTime' => $end->copy()->startOfDay()->format('Y-m-d\TH:i:s'), 'timeZone' => $tz],
            'attendees' => [['emailAddress' => ['address' => $calendar->calendar_id], 'type' => 'resource']],
        ])->throw()->json('id');
    }

    public function get(Display $display, string $eventId): ?array
    {
        $response = $this->http($display)->get(self::GRAPH.'/me/events/'.rawurlencode($eventId), ['$select' => self::SELECT]);

        if ($response->notFound()) {
            return null;
        }

        $event = $response->throw()->json();

        return ($event['isCancelled'] ?? false) ? null : $this->normalise($event);
    }

    public function update(Display $display, string $eventId, ?string $title, ?Carbon $start, ?Carbon $end): void
    {
        $patch = array_filter([
            'subject' => $title,
            'start' => $start ? ['dateTime' => $start->copy()->utc()->format('Y-m-d\TH:i:s'), 'timeZone' => 'UTC'] : null,
            'end' => $end ? ['dateTime' => $end->copy()->utc()->format('Y-m-d\TH:i:s'), 'timeZone' => 'UTC'] : null,
        ]);

        $this->http($display)->patch(self::GRAPH.'/me/events/'.rawurlencode($eventId), $patch)->throw();
    }

    public function delete(Display $display, string $eventId): void
    {
        $this->http($display)->delete(self::GRAPH.'/me/events/'.rawurlencode($eventId))->throw();
    }

    public function list(Display $display, Carbon $from, Carbon $to): array
    {
        $calendar = $display->calendar;

        // The same split as EventService: a room mailbox is read as its own user, any other
        // calendar as a named calendar of the account.
        $events = $calendar->room
            ? $this->outlook->fetchEventsByUser(
                outlookAccount: $calendar->outlookAccount,
                emailAddress: $calendar->calendar_id,
                startDateTime: $from,
                endDateTime: $to,
                useAppOnlyToken: $calendar->outlookAccount->booking_method === OutlookBookingMethod::ADMIN_CONSENT,
            )
            : $this->outlook->fetchEventsByCalendar($calendar->outlookAccount, $calendar->calendar_id, $from, $to);

        return array_map(fn (array $e) => $this->normalise($e), $events);
    }

    public function listOwn(Display $display, Carbon $from, Carbon $to): array
    {
        $events = $this->http($display)->get(self::GRAPH.'/me/calendarView', [
            'startDateTime' => $from->copy()->utc()->toIso8601String(),
            'endDateTime' => $to->copy()->utc()->toIso8601String(),
            '$select' => self::SELECT,
            '$top' => 250,
        ])->throw()->json('value', []);

        return array_map(fn (array $e) => $this->normalise($e), $events);
    }

    private function http(Display $display): PendingRequest
    {
        return Http::acceptJson()
            ->withToken($this->outlook->accessTokenFor($display->calendar->outlookAccount))
            ->withHeaders(['Prefer' => 'outlook.timezone="UTC"'])
            ->timeout(20);
    }

    private function normalise(array $event): array
    {
        $allDay = (bool) ($event['isAllDay'] ?? false);
        $time = fn (array $t) => Carbon::parse($t['dateTime'], $t['timeZone'] ?? 'UTC');

        return [
            'id' => $event['id'],
            'title' => (string) ($event['subject'] ?? ''),
            'start' => $allDay ? $time($event['start'])->toDateString() : $time($event['start'])->toIso8601String(),
            'end' => $allDay ? $time($event['end'])->toDateString() : $time($event['end'])->toIso8601String(),
            'allDay' => $allDay,
        ];
    }
}
