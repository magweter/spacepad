<?php

use App\Models\CalDAVAccount;
use App\Models\Display;
use App\Services\CalDAVService;
use App\Services\GoogleService;
use App\Services\OutlookService;
use App\Support\PortalEvents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Socialite\Facades\Socialite;

uses(RefreshDatabase::class);

/**
 * A calendar call that hangs held the tablet's request until nginx gave up after 99 seconds and
 * answered 504. These calls run inside a tablet's request, so they must give up long before that.
 */
beforeEach(function () {
    config([
        'services.google.client_id' => 'test-client-id',
        'services.google.client_secret' => 'test-client-secret',
        'services.google.calendar_redirect' => 'https://spacepad.test/google-accounts/callback',
    ]);
});

test('the google client gives up on a calendar that does not answer', function () {
    $service = new GoogleService;
    $http = (fn () => $this->client)->call($service)->getHttpClient();

    expect($http->getConfig('timeout'))->toBe(10)
        ->and($http->getConfig('connect_timeout'))->toBe(5);
});

test('the google client keeps the options google sets on its own client', function () {
    $service = new GoogleService;
    $http = (fn () => $this->client)->call($service)->getHttpClient();

    // Without these, an error answer throws inside Guzzle instead of reaching our own handling,
    // and relative API paths have no host.
    expect($http->getConfig('http_errors'))->toBeFalse()
        ->and((string) $http->getConfig('base_uri'))->toBe('https://www.googleapis.com');
});

test('the microsoft app-only token request gives up when microsoft does not answer', function () {
    $sent = null;
    Http::fake(function (Request $request, array $options) use (&$sent) {
        $sent = $options;

        return Http::response(['access_token' => 'app-token', 'expires_in' => 3600]);
    });

    $service = app(OutlookService::class);
    $token = (fn () => $this->getAppOnlyToken('tenant-id'))->call($service);

    expect($token)->toBe('app-token')
        ->and($sent['timeout'])->toBe(10)
        ->and($sent['connect_timeout'])->toBe(5);
});

/**
 * The options the next request built by the Http facade is sent with.
 */
function optionsOfNextHttpCall(): array
{
    $sent = null;
    Http::fake(function (Request $request, array $options) use (&$sent) {
        $sent = $options;

        return Http::response();
    });

    Http::get('https://api.example.test/ping');

    return $sent;
}

test('a call that sets no timeout of its own gives up after the app wide default', function () {
    $sent = optionsOfNextHttpCall();

    expect($sent['timeout'])->toBe(15)
        ->and($sent['connect_timeout'])->toBe(5);
});

test('reading events for a portal page puts the app wide default back afterwards', function () {
    config(['services.events.cache_enabled' => false]);
    $display = Display::factory()->create();

    // The calendar is not reachable in a test: the page gives up on the room either way.
    Http::fake(fn () => Http::response([], 500));
    PortalEvents::for($display);

    $sent = optionsOfNextHttpCall();

    expect($sent['timeout'])->toBe(15)
        ->and($sent['connect_timeout'])->toBe(5);
});

test('the caldav client gives up on a server that does not answer', function () {
    $account = CalDAVAccount::factory()->create();
    $service = new CalDAVService;
    (fn () => $this->configureClient($account))->call($service);
    $client = (fn () => $this->client)->call($service);
    $curl = (fn () => $this->curlSettings)->call($client);

    expect($curl[CURLOPT_TIMEOUT])->toBe(10)
        ->and($curl[CURLOPT_CONNECTTIMEOUT])->toBe(5);
});

test('signing in with google or microsoft gives up when the provider does not answer', function (string $driver) {
    config([
        "services.{$driver}.client_id" => 'test-client-id',
        "services.{$driver}.client_secret" => 'test-client-secret',
        "services.{$driver}.redirect" => 'https://spacepad.test/callback',
    ]);

    $http = (fn () => $this->getHttpClient())->call(Socialite::driver($driver));

    expect($http->getConfig('timeout'))->toBe(15)
        ->and($http->getConfig('connect_timeout'))->toBe(5);
})->with(['google', 'microsoft']);
