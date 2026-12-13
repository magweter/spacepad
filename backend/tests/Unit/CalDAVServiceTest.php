<?php

use App\Models\CalDAVAccount;
use App\Services\CalDAVService;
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

test('caldav lists calendars in the discovered home or the legacy collection', function (array $discovery, string $home) {
    $origin = 'https://dav.example.test';
    $account = new CalDAVAccount(['url' => $origin.'/dav', 'username' => 'user', 'password' => 'password']);
    $client = Mockery::mock(Client::class.'[send]', [['baseUri' => $account->url]]);
    $service = Mockery::mock(CalDAVService::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('makeClient')->once()->andReturn($client);

    foreach ($discovery as [$path, $properties]) {
        $client->shouldReceive('send')->once()->ordered()
            ->with(Mockery::on(fn (RequestInterface $request) => $request->getMethod() === 'PROPFIND'
                && $request->getUrl() === $origin.$path && $request->getHeader('Depth') === '0'))
            ->andReturn(is_int($properties) ? new Response($properties) : caldavPropertyResponse($path, $properties));
    }

    $calendar = $home.'boardroom/';
    $client->shouldReceive('send')->once()->ordered()
        ->with(Mockery::on(fn (RequestInterface $request) => $request->getMethod() === 'PROPFIND'
            && $request->getUrl() === $origin.$home && $request->getHeader('Depth') === '1'))
        ->andReturn(caldavPropertyResponse($calendar, '
            <d:resourcetype><d:collection/><c:calendar/></d:resourcetype>
            <d:displayname>Boardroom</d:displayname>
            <c:calendar-description>Meeting room</c:calendar-description>
        '));

    expect($service->fetchCalendars($account))->toBe([
        ['id' => $calendar, 'name' => 'Boardroom', 'description' => 'Meeting room'],
    ]);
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
