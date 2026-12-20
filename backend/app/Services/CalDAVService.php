<?php

namespace App\Services;

use App\Models\CalDAVAccount;
use DOMDocument;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Sabre\DAV\Client;
use Sabre\DAV\Xml\Property\ResourceType;
use Sabre\HTTP\ClientHttpException;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Reader;
use UnexpectedValueException;

class CalDAVService
{
    private const CALENDAR_HOME_SET = '{urn:ietf:params:xml:ns:caldav}calendar-home-set';

    private const CURRENT_USER_PRINCIPAL = '{DAV:}current-user-principal';

    /** Seconds a call to a CalDAV server may take; a tablet waits on the events call. */
    private const REQUEST_TIMEOUT = 10;

    private const CONNECT_TIMEOUT = 5;

    private Client $client;

    public function __construct()
    {
        $this->client = new Client([
            'baseUri' => '',
            'userName' => '',
            'password' => '',
        ]);
    }

    private function configureClient(CalDAVAccount $account): void
    {
        $this->client = $this->makeClient([
            'baseUri' => rtrim($account->url, '/'),
            'userName' => $account->username,
            'password' => $account->password,
        ]);
    }

    public function fetchCalendars(CalDAVAccount $account): array
    {
        $this->configureClient($account);

        try {
            $response = $this->client->propFind($this->calendarHome($account), [
                '{DAV:}resourcetype',
                '{DAV:}displayname',
                '{urn:ietf:params:xml:ns:caldav}calendar-description',
            ], 1);

            $calendars = [];
            foreach ($response as $path => $properties) {
                if (! isset($properties['{DAV:}resourcetype'])) {
                    continue;
                }

                $resourceType = $properties['{DAV:}resourcetype'];
                if (! $resourceType instanceof ResourceType ||
                    ! $resourceType->is('{urn:ietf:params:xml:ns:caldav}calendar')) {
                    continue;
                }

                // A calendar whose address we cannot place on this server is left out, so the
                // others can still be chosen.
                $id = $this->urlOnServer($this->client, $path);
                if ($id === null) {
                    continue;
                }

                $calendars[] = [
                    'id' => $id,
                    'name' => $properties['{DAV:}displayname'] ?? basename($path),
                    'description' => $properties['{urn:ietf:params:xml:ns:caldav}calendar-description'] ?? '',
                ];
            }

            return $calendars;
        } catch (\Exception $e) {
            throw new \Exception('Failed to fetch calendars: '.$e->getMessage());
        }
    }

    /**
     * The collection holding the calendars, found by CalDAV discovery (RFC 4791, RFC 5397) from the
     * address the account was connected with. That can be the CalDAV root, which leads to the user's
     * own calendars, or the URL of another principal such as a room. Servers that do not support
     * discovery keep the former fixed path.
     */
    private function calendarHome(CalDAVAccount $account): string
    {
        try {
            $properties = $this->client->propFind('', [self::CALENDAR_HOME_SET, self::CURRENT_USER_PRINCIPAL]);
            $home = $this->hrefOnServer($this->client, $properties[self::CALENDAR_HOME_SET] ?? null);

            if ($home === null && ($url = $this->hrefOnServer($this->client, $properties[self::CURRENT_USER_PRINCIPAL] ?? null)) !== null) {
                $principal = $this->client->propFind($url, [self::CALENDAR_HOME_SET]);
                $home = $this->hrefOnServer($this->client, $principal[self::CALENDAR_HOME_SET] ?? null);
            }

            if ($home !== null) {
                return $home;
            }
        } catch (ClientHttpException $e) {
            // Some servers only support PROPFIND on the calendar collection itself.
            if (! in_array($e->getHttpStatus(), [404, 405], true)) {
                throw $e;
            }
        }

        return rtrim($account->url, '/')."/calendars/$account->username/";
    }

    private function hrefOnServer(Client $client, mixed $property): ?string
    {
        foreach (is_array($property) ? $property : [] as $element) {
            if (($element['name'] ?? null) === '{DAV:}href') {
                $href = $element['value'] ?? null;
                if (is_string($href) && ($url = $this->urlOnServer($client, $href)) !== null) {
                    return $url;
                }
            }
        }

        return null;
    }

    private function urlOnServer(Client $client, string $href): ?string
    {
        // A leading double slash in a DAV path is part of the path, not an authority.
        if (str_starts_with($href, '/')) {
            $path = substr($href, 0, strcspn($href, '#'));
        } else {
            $parts = parse_url($href);
            $path = $parts['path'] ?? null;
            if (is_string($path) && isset($parts['query'])) {
                $path .= '?'.$parts['query'];
            }
        }

        return is_string($path) && str_starts_with($path, '/')
            ? $client->getAbsoluteUrl('/').substr($path, 1)
            : null;
    }

    /**
     * The address of a calendar, or of an event in it, on the account's own server. The calendar ID
     * is stored from what the portal sent, and every request carries the account's credentials, so an
     * address that resolves to any other host is refused here. On the hosted service only the
     * account's own address was checked against our network before it was saved.
     */
    private function onAccountServer(string $url): string
    {
        $absolute = $this->client->getAbsoluteUrl($url);

        if (! str_starts_with($absolute, $this->client->getAbsoluteUrl('/'))) {
            throw new UnexpectedValueException('Calendar is not on the CalDAV server of this account');
        }

        return $absolute;
    }

    public function fetchEvents(
        CalDAVAccount $caldavAccount,
        string $calendarId,
        Carbon $startDateTime,
        Carbon $endDateTime
    ): array {
        $this->configureClient($caldavAccount);

        $query = <<<XML
<?xml version="1.0" encoding="utf-8" ?>
<C:calendar-query xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:caldav">
    <D:prop>
        <D:getetag/>
        <C:calendar-data/>
    </D:prop>
    <C:filter>
        <C:comp-filter name="VCALENDAR">
            <C:comp-filter name="VEVENT">
                <C:time-range start="{$startDateTime->format('Ymd\THis\Z')}" end="{$endDateTime->format('Ymd\THis\Z')}"/>
            </C:comp-filter>
        </C:comp-filter>
    </C:filter>
</C:calendar-query>
XML;

        try {
            $response = $this->client->request('REPORT', $this->onAccountServer($calendarId), $query, [
                'Depth' => 1,
                'Content-Type' => 'application/xml; charset=utf-8',
            ]);

            if ($response['statusCode'] !== 207) {
                throw new \Exception("Unexpected status code {$response['statusCode']}");
            }

            return $this->parseEvents($response['body']);
        } catch (\Exception $e) {
            throw new \Exception('CalDAV request failed: '.$e->getMessage());
        }
    }

    /**
     * The VEVENTs in a calendar-query multi-status response.
     *
     * @return array<int, array<string, mixed>>
     */
    public function parseEvents(string $body): array
    {
        $events = [];

        // Parsed as XML: the namespace prefix is the server's choice, and the data can be escaped.
        $document = new DOMDocument;
        if ($body === '' || ! $document->loadXML($body, LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw new UnexpectedValueException('Invalid XML in CalDAV response');
        }

        foreach ($document->getElementsByTagNameNS('urn:ietf:params:xml:ns:caldav', 'calendar-data') as $node) {
            // Some servers end lines with a bare CR, which the iCalendar parser does not split on.
            $icalData = preg_replace('/\r\n?/', "\n", trim($node->textContent));
            if ($icalData === '') {
                continue;
            }

            $vcalendar = Reader::read($icalData);
            foreach ($vcalendar->select('VEVENT') as $vevent) {
                if (! isset($vevent->DTSTART)) {
                    continue;
                }

                $isAllDay = $vevent->DTSTART->hasTime() === false;
                $start = $vevent->DTSTART->getDateTime();
                $end = $this->effectiveEnd($vevent, $start, $isAllDay);

                $organizerName = null;
                if (isset($vevent->ORGANIZER)) {
                    $cn = $vevent->ORGANIZER['CN'] ?? null;
                    $organizerName = $cn ? (string) $cn : null;
                    if (! $organizerName) {
                        $val = (string) $vevent->ORGANIZER;
                        $organizerName = str_starts_with($val, 'mailto:') ? substr($val, 7) : ($val ?: null);
                    }
                }

                $events[] = [
                    'id' => (string) $vevent->UID,
                    'summary' => (string) $vevent->SUMMARY,
                    'description' => (string) $vevent->DESCRIPTION,
                    'location' => (string) $vevent->LOCATION,
                    'organizer_name' => $organizerName,
                    // An all-day event is a date, not an instant: it is handed on as one, so it
                    // can be placed on the display's own midnight instead of the server's.
                    'start' => $isAllDay ? $start->format('Y-m-d') : $start->format('Y-m-d\TH:i:sP'),
                    'end' => $isAllDay ? $end->format('Y-m-d') : $end->format('Y-m-d\TH:i:sP'),
                    'timezone' => $start->getTimezone()->getName() ?? $end->getTimezone()->getName() ?? 'UTC',
                    'isAllDay' => $isAllDay,
                    'isFree' => strtoupper((string) ($vevent->TRANSP ?? '')) === 'TRANSPARENT',
                ];
            }
        }

        return $events;
    }

    /**
     * When an event ends, also for the events that do not say so with DTEND.
     *
     * DTEND is optional in iCalendar: an event can give a DURATION instead, or neither, in which
     * case an all-day event lasts its one day and a timed event is a moment (RFC 5545, 3.6.1).
     */
    private function effectiveEnd(VEvent $vevent, \DateTimeImmutable $start, bool $isAllDay): \DateTimeImmutable
    {
        if (isset($vevent->DTEND)) {
            return $vevent->DTEND->getDateTime();
        }

        if (isset($vevent->DURATION)) {
            return $start->add($vevent->DURATION->getDateInterval());
        }

        return $isAllDay ? $start->modify('+1 day') : $start;
    }

    /**
     * Create an event in CalDAV calendar.
     *
     * @return string|null Event UID
     *
     * @throws \Exception
     */
    public function createEvent(
        CalDAVAccount $caldavAccount,
        string $calendarId,
        string $summary,
        Carbon $start,
        Carbon $end,
        ?string $description = null,
        array $attendees = []
    ): ?string {
        $this->configureClient($caldavAccount);

        // Create VCalendar with VEvent
        $vcalendar = new VCalendar;
        $vevent = $vcalendar->createComponent('VEVENT');

        $uid = Str::uuid()->toString();
        $vevent->UID = $uid;
        $vevent->SUMMARY = $summary;

        // Set DTSTART and DTEND - VObject handles DateTime objects directly
        $vevent->DTSTART = $start;
        $vevent->DTEND = $end;
        $vevent->DTSTAMP = now();
        if ($description !== null && $description !== '') {
            $vevent->DESCRIPTION = $description;
        }
        foreach ($attendees as $email) {
            $vevent->add('ATTENDEE', 'mailto:'.$email, ['RSVP' => 'TRUE', 'ROLE' => 'REQ-PARTICIPANT']);
        }

        $vcalendar->add($vevent);

        // Generate event filename
        $filename = $uid.'.ics';

        try {
            // PUT the event to the calendar - trim trailing slash from calendarId to avoid double slashes
            $path = rtrim($calendarId, '/').'/'.$filename;
            $response = $this->client->request('PUT', $this->onAccountServer($path), $vcalendar->serialize(), [
                'Content-Type' => 'text/calendar; charset=utf-8',
            ]);

            if ($response['statusCode'] >= 200 && $response['statusCode'] < 300) {
                return $uid;
            }

            throw new \Exception("Failed to create CalDAV event: Status code {$response['statusCode']}");
        } catch (\Exception $e) {
            throw new \Exception('Failed to create CalDAV event: '.$e->getMessage());
        }
    }

    /**
     * Delete an event from CalDAV calendar.
     *
     * @throws \Exception
     */
    public function deleteEvent(
        CalDAVAccount $caldavAccount,
        string $calendarId,
        string $eventId
    ): void {
        $this->configureClient($caldavAccount);

        // Generate event filename (assuming .ics extension)
        $filename = $eventId.'.ics';

        try {
            // DELETE the event from the calendar - trim trailing slash from calendarId to avoid double slashes
            $path = rtrim($calendarId, '/').'/'.$filename;
            $response = $this->client->request('DELETE', $this->onAccountServer($path));

            if ($response['statusCode'] < 200 || $response['statusCode'] >= 300) {
                throw new \Exception("Failed to delete CalDAV event: Status code {$response['statusCode']}");
            }
        } catch (\Exception $e) {
            throw new \Exception('Failed to delete CalDAV event: '.$e->getMessage());
        }
    }

    /**
     * Check if the CalDAV server is accessible and credentials are valid
     *
     * @param  string  $url  The CalDAV server URL
     * @param  string  $username  The username for authentication
     * @param  string  $password  The password for authentication
     * @return array{success: bool, message: string} Connection test result
     */
    public function checkConnection(string $url, string $username, string $password): array
    {
        try {
            $settings = [
                'baseUri' => rtrim($url, '/'),
                'userName' => $username,
                'password' => $password,
            ];

            $client = $this->makeClient($settings);

            $response = $client->propFind('', [
                self::CURRENT_USER_PRINCIPAL,
                self::CALENDAR_HOME_SET,
            ], 0);

            if (isset($response[self::CURRENT_USER_PRINCIPAL])
                || $this->hrefOnServer($client, $response[self::CALENDAR_HOME_SET] ?? null) !== null) {
                return [
                    'success' => true,
                    'message' => 'Successfully connected to CalDAV server',
                ];
            }

            return [
                'success' => false,
                'message' => 'Failed to connect to CalDAV server: Could not find a calendar home or principal URL',
            ];

        } catch (\Exception $e) {
            // The server was named by the customer. Its status line or the transport error
            // would turn this check into a port scanner, so only the outcome goes back.
            logger()->warning('CalDAV connection check failed', [
                'host' => parse_url($url, PHP_URL_HOST),
                'error' => $e->getMessage(),
            ]);

            $status = $e instanceof ClientHttpException ? $e->getHttpStatus() : null;

            return [
                'success' => false,
                'message' => in_array($status, [401, 403], true)
                    ? 'The CalDAV server did not accept the user name and password.'
                    : 'Could not connect to the CalDAV server. Check the address and try again.',
            ];
        }
    }

    /**
     * On the hosted service the address was checked against our own network before it was
     * saved; a redirect would be a way around that check, so none are followed there.
     */
    protected function makeClient(array $settings): Client
    {
        $client = config('settings.is_self_hosted')
            ? new Client($settings)
            : new class($settings) extends Client
            {
                protected $maxRedirects = 0;
            };

        // Events are read inside a tablet's request. Without these curl waits for ever on a
        // server that does not answer, and the tablet gets a 504 from nginx after 99 seconds.
        $client->addCurlSetting(CURLOPT_TIMEOUT, self::REQUEST_TIMEOUT);
        $client->addCurlSetting(CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT);

        return $client;
    }
}
