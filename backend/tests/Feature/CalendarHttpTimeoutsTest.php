<?php

use App\Services\GoogleService;
use App\Services\OutlookService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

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
