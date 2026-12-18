<?php

use App\Models\CalDAVAccount;
use App\Services\CalDAVService;
use Illuminate\Support\Carbon;
use Sabre\DAV\Client;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\Response;

function caldavPropertyResponse(string $path, string $properties): Response
{
    return new Response(207, [], <<<XML
        <d:multistatus xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">
            <d:response>
                <d:href>{$path}</d:href>
                <d:propstat>
                    <d:prop>{$properties}</d:prop>
                    <d:status>HTTP/1.1 200 OK</d:status>
                </d:propstat>
            </d:response>
        </d:multistatus>
        XML);
}

test('caldav lists calendars and reads the selected calendar on the configured server', function (array $discovery, string $home, string $hrefOrigin, string $query) {
    $origin = 'https://dav.example.test:8443';
    $account = new CalDAVAccount(['url' => $origin.'/dav', 'username' => 'user', 'password' => 'password']);
    $client = Mockery::mock(Client::class.'[send]', [['baseUri' => $account->url]]);
    $service = Mockery::mock(CalDAVService::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('makeClient')->twice()->andReturn($client);

    foreach ($discovery as [$path, $properties]) {
        $client->shouldReceive('send')->once()->ordered()
            ->with(Mockery::on(fn (RequestInterface $request) => $request->getMethod() === 'PROPFIND'
                && $request->getUrl() === $origin.$path && $request->getHeader('Depth') === '0'))
            ->andReturn(is_int($properties) ? new Response($properties) : caldavPropertyResponse($path, $properties));
    }

    $calendar = $home.'boardroom/'.$query;
    $client->shouldReceive('send')->once()->ordered()
        ->with(Mockery::on(fn (RequestInterface $request) => $request->getMethod() === 'PROPFIND'
            && $request->getUrl() === $origin.$home && $request->getHeader('Depth') === '1'))
        ->andReturn(caldavPropertyResponse($hrefOrigin.$calendar, '
            <d:resourcetype><d:collection/><c:calendar/></d:resourcetype>
            <d:displayname>Boardroom</d:displayname>
            <c:calendar-description>Meeting room</c:calendar-description>
        '));

    $client->shouldReceive('send')->once()->ordered()
        ->with(Mockery::on(fn (RequestInterface $request) => $request->getMethod() === 'REPORT'
            && $request->getUrl() === $origin.$calendar))
        ->andReturn(caldavPropertyResponse($calendar, ''));

    $calendars = $service->fetchCalendars($account);
    expect($calendars)->toBe([
        ['id' => $origin.$calendar, 'name' => 'Boardroom', 'description' => 'Meeting room'],
    ]);

    $start = Carbon::parse('2026-12-13T14:00:00Z');
    expect($service->fetchEvents($account, $calendars[0]['id'], $start, $start->copy()->addHour()))->toBe([]);
})->with([
    'home advertised alongside the authenticated principal' => [
        [['/dav', '
            <c:calendar-home-set><d:href>https://alias.example.test//homes/room/</d:href></c:calendar-home-set>
            <d:current-user-principal><d:href>/principals/user/</d:href></d:current-user-principal>
        ']],
        '//homes/room/',
    ],
    'home advertised on the authenticated principal' => [
        [
            ['/dav', '<d:current-user-principal><d:href>/principals/user/</d:href></d:current-user-principal>'],
            ['/principals/user/', '<c:calendar-home-set><d:href>/homes/user/</d:href></c:calendar-home-set>'],
        ],
        '/homes/user/',
    ],
    'no discovery properties' => [[['/dav', '']], '/dav/calendars/user/'],
    'discovery PROPFIND not allowed' => [[['/dav', 405]], '/dav/calendars/user/'],
])->with([
    'path without query' => ['', ''],
    'path with query' => ['', '?view=room'],
    'absolute href with query' => ['https://alias.example.test', '?view=room'],
]);

test('caldav connection accepts an authenticated principal or a usable direct calendar home', function (string $properties, bool $success) {
    $url = 'https://dav.example.test/principals/room/';
    $client = Mockery::mock(Client::class.'[send]', [['baseUri' => rtrim($url, '/')]]);
    $service = Mockery::mock(CalDAVService::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('makeClient')->once()->andReturn($client);
    $client->shouldReceive('send')->once()
        ->with(Mockery::on(fn (RequestInterface $request) => $request->getMethod() === 'PROPFIND'
            && $request->getUrl() === rtrim($url, '/')
            && $request->getHeader('Depth') === '0'
            && str_contains($request->getBodyAsString(), 'current-user-principal')
            && str_contains($request->getBodyAsString(), 'calendar-home-set')))
        ->andReturn(caldavPropertyResponse('/principals/room', $properties));

    expect($service->checkConnection($url, 'user', 'password')['success'])->toBe($success);
})->with([
    'direct room calendar home only' => ['<c:calendar-home-set><d:href>/homes/room/</d:href></c:calendar-home-set>', true],
    'authenticated principal only' => ['<d:current-user-principal><d:href>/principals/user/</d:href></d:current-user-principal>', true],
    'unusable calendar home' => ['<c:calendar-home-set><d:href>relative</d:href></c:calendar-home-set>', false],
]);

test('caldav reads escaped calendar data with a different namespace prefix and bare carriage returns', function () {
    $body = <<<'XML'
        <d:multistatus xmlns:d="DAV:" xmlns:custom="urn:ietf:params:xml:ns:caldav">
            <d:response><d:propstat><d:prop>
                <custom:calendar-data>BEGIN:VCALENDAR&#13;VERSION:2.0&#13;BEGIN:VEVENT&#13;UID:room-1&#13;DTSTART:20261213T140000Z&#13;DTEND:20261213T150000Z&#13;SUMMARY:Planning &amp; Review&#13;END:VEVENT&#13;END:VCALENDAR</custom:calendar-data>
            </d:prop></d:propstat></d:response>
        </d:multistatus>
        XML;

    $events = (new CalDAVService)->parseEvents($body);

    expect($events)->toHaveCount(1)
        ->and($events[0])->toMatchArray([
            'id' => 'room-1',
            'summary' => 'Planning & Review',
            'start' => '2026-12-13T14:00:00+00:00',
            'end' => '2026-12-13T15:00:00+00:00',
        ]);
});

test('caldav does not treat malformed XML as an empty calendar', function () {
    expect(fn () => (new CalDAVService)->parseEvents('<d:multistatus xmlns:d="DAV:">'))
        ->toThrow(UnexpectedValueException::class, 'Invalid XML in CalDAV response');
});

test('caldav leaves out a calendar it cannot place on the server and lists the others', function () {
    $origin = 'https://dav.example.test';
    $account = new CalDAVAccount(['url' => $origin.'/dav', 'username' => 'user', 'password' => 'password']);
    $client = Mockery::mock(Client::class.'[send]', [['baseUri' => $account->url]]);
    $service = Mockery::mock(CalDAVService::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('makeClient')->once()->andReturn($client);

    $client->shouldReceive('send')->once()->ordered()
        ->with(Mockery::on(fn (RequestInterface $request) => $request->getMethod() === 'PROPFIND'
            && $request->getUrl() === $origin.'/dav' && $request->getHeader('Depth') === '0'))
        ->andReturn(caldavPropertyResponse('/dav', ''));

    $calendar = fn (string $href, string $name) => <<<XML
        <d:response>
            <d:href>{$href}</d:href>
            <d:propstat>
                <d:prop>
                    <d:resourcetype><d:collection/><c:calendar/></d:resourcetype>
                    <d:displayname>{$name}</d:displayname>
                </d:prop>
                <d:status>HTTP/1.1 200 OK</d:status>
            </d:propstat>
        </d:response>
        XML;

    $client->shouldReceive('send')->once()->ordered()
        ->with(Mockery::on(fn (RequestInterface $request) => $request->getMethod() === 'PROPFIND'
            && $request->getUrl() === $origin.'/dav/calendars/user/' && $request->getHeader('Depth') === '1'))
        ->andReturn(new Response(207, [], '<d:multistatus xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">'
            .$calendar('calendars/user/odd/', 'Odd')
            .$calendar('/dav/calendars/user/boardroom/', 'Boardroom')
            .'</d:multistatus>'));

    expect($service->fetchCalendars($account))->toBe([
        ['id' => $origin.'/dav/calendars/user/boardroom/', 'name' => 'Boardroom', 'description' => ''],
    ]);
});

function caldavServiceOn(string $url): array
{
    $account = new CalDAVAccount(['url' => $url, 'username' => 'user', 'password' => 'password']);
    $client = Mockery::mock(Client::class.'[send]', [['baseUri' => rtrim($url, '/')]]);
    $service = Mockery::mock(CalDAVService::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('makeClient')->andReturn($client);

    return [$service, $client, $account];
}

// Refused before any request: the client is told to expect none.
test('caldav sends nothing for a calendar that is not on the account server', function (string $calendarId) {
    [$service, $client, $account] = caldavServiceOn('https://dav.example.test:8443/dav');
    $client->shouldNotReceive('send');
    $start = Carbon::parse('2026-12-13T14:00:00Z');

    expect(fn () => $service->fetchEvents($account, $calendarId, $start, $start->copy()->addHour()))
        ->toThrow(Exception::class);
    expect(fn () => $service->createEvent($account, $calendarId, 'Booked', $start, $start->copy()->addHour()))
        ->toThrow(Exception::class);
    expect(fn () => $service->deleteEvent($account, $calendarId, 'event-1'))
        ->toThrow(Exception::class);
})->with([
    'another host' => ['http://10.0.0.5/admin/'],
    'same host, another port' => ['https://dav.example.test/calendars/user/work/'],
    'same host, another scheme' => ['http://dav.example.test:8443/calendars/user/work/'],
    'protocol-relative' => ['//internal.example.test/calendars/'],
    'host hidden behind user info' => ['https://dav.example.test:8443@internal.example.test/calendars/'],
    'look-alike host' => ['https://dav.example.test:8443.internal.example.test/calendars/'],
]);

test('caldav still reads, books and deletes on a calendar of the account server', function (string $calendarId) {
    $origin = 'https://dav.example.test:8443';
    [$service, $client, $account] = caldavServiceOn($origin.'/dav');
    $start = Carbon::parse('2026-12-13T14:00:00Z');

    $client->shouldReceive('send')->once()->ordered()
        ->with(Mockery::on(fn (RequestInterface $request) => $request->getMethod() === 'REPORT'
            && $request->getUrl() === $origin.'/dav/calendars/user/work/'))
        ->andReturn(caldavPropertyResponse('/dav/calendars/user/work/', ''));
    $client->shouldReceive('send')->once()->ordered()
        ->with(Mockery::on(fn (RequestInterface $request) => $request->getMethod() === 'PUT'
            && str_starts_with($request->getUrl(), $origin.'/dav/calendars/user/work/')))
        ->andReturn(new Response(201));
    $client->shouldReceive('send')->once()->ordered()
        ->with(Mockery::on(fn (RequestInterface $request) => $request->getMethod() === 'DELETE'
            && $request->getUrl() === $origin.'/dav/calendars/user/work/event-1.ics'))
        ->andReturn(new Response(204));

    expect($service->fetchEvents($account, $calendarId, $start, $start->copy()->addHour()))->toBe([]);
    expect($service->createEvent($account, $calendarId, 'Booked', $start, $start->copy()->addHour()))->toBeString();
    $service->deleteEvent($account, $calendarId, 'event-1');
})->with([
    'stored as a path (calendars saved before discovery)' => ['/dav/calendars/user/work/'],
    'stored as an address on the server' => ['https://dav.example.test:8443/dav/calendars/user/work/'],
]);
