<?php

use App\Models\GoogleAccount;
use App\Models\OutlookAccount;
use App\Services\GoogleService;
use App\Services\OutlookService;
use Google\Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/*
 * Both tests guard a token round trip that used to run inside a tablet's request on every
 * events cache miss: about two seconds for Microsoft, a few hundred milliseconds for Google.
 */

function fakeMicrosoft(): void
{
    Http::fake([
        'login.microsoftonline.com/*' => Http::response(['access_token' => 'app-only', 'expires_in' => 3599]),
        'graph.microsoft.com/*' => Http::response(['value' => []]),
    ]);
}

function tokenRequests(): int
{
    return Http::recorded(fn (Request $request) => str_contains($request->url(), 'login.microsoftonline.com'))->count();
}

it('reuses the outlook app-only token across fetches', function () {
    fakeMicrosoft();
    $account = OutlookAccount::factory()->business()->create();
    $service = app(OutlookService::class);

    foreach (range(1, 3) as $ignored) {
        $service->fetchEventsByUser($account, 'room@example.com', now()->startOfDay(), now()->endOfDay(), true);
    }

    expect(tokenRequests())->toBe(1);

    Http::recorded(fn (Request $request) => str_contains($request->url(), 'graph.microsoft.com'))
        ->each(fn ($pair) => expect($pair[0]->header('Authorization')[0])->toBe('Bearer app-only'));
});

it('keeps app-only tokens apart per tenant', function () {
    fakeMicrosoft();
    $service = app(OutlookService::class);

    foreach (OutlookAccount::factory()->business()->count(2)->create() as $account) {
        $service->fetchEventsByUser($account, 'room@example.com', now()->startOfDay(), now()->endOfDay(), true);
    }

    expect(tokenRequests())->toBe(2);
});

it('asks for a new app-only token once the cached one is about to expire', function () {
    fakeMicrosoft();
    $account = OutlookAccount::factory()->business()->create();
    $service = app(OutlookService::class);

    $service->fetchEventsByUser($account, 'room@example.com', now()->startOfDay(), now()->endOfDay(), true);

    // The token lives 3599 seconds and is kept five minutes shorter than that.
    Carbon::setTestNow(now()->addSeconds(3599 - 300 + 1));
    $account->update(['token_expires_at' => now()->addHour()]);

    $service->fetchEventsByUser($account, 'room@example.com', now()->startOfDay(), now()->endOfDay(), true);

    expect(tokenRequests())->toBe(2);
});

it('does not cache a failed app-only token request', function () {
    Http::fake([
        'login.microsoftonline.com/*' => Http::sequence()
            ->push(['error_description' => 'nope'], 400)
            ->push(['access_token' => 'app-only', 'expires_in' => 3599]),
        'graph.microsoft.com/*' => Http::response(['value' => []]),
    ]);
    $account = OutlookAccount::factory()->business()->create();
    $fetch = fn () => app(OutlookService::class)
        ->fetchEventsByUser($account, 'room@example.com', now()->startOfDay(), now()->endOfDay(), true);

    expect($fetch)->toThrow(Exception::class);
    expect($fetch())->toBe([]);
    expect(tokenRequests())->toBe(2);
});

/**
 * Runs GoogleService's private ensureAuthenticated against a mocked Google client.
 */
function ensureGoogleAuthenticated(GoogleAccount $account, Client $client): void
{
    $service = new GoogleService;
    $property = new ReflectionProperty(GoogleService::class, 'client');
    $property->setValue($service, $client);

    (new ReflectionMethod(GoogleService::class, 'ensureAuthenticated'))->invoke($service, $account);
}

it('does not refresh a google token that is still valid', function () {
    $account = GoogleAccount::factory()->create(['token_expires_at' => now()->addMinutes(30)]);

    $client = Mockery::mock(Client::class);
    $client->shouldReceive('setAccessToken')->once()->with($account->token);
    $client->shouldNotReceive('fetchAccessTokenWithRefreshToken');

    ensureGoogleAuthenticated($account, $client);
});

it('refreshes a google token that has expired or is about to', function (Carbon $expiresAt) {
    $account = GoogleAccount::factory()->create(['token_expires_at' => $expiresAt]);

    $client = Mockery::mock(Client::class);
    $client->shouldReceive('setAccessToken');
    $client->shouldReceive('fetchAccessTokenWithRefreshToken')
        ->once()
        ->andReturn(['access_token' => 'fresh', 'expires_in' => 3599]);

    ensureGoogleAuthenticated($account, $client);

    expect($account->fresh()->token)->toBe('fresh')
        ->and($account->fresh()->token_expires_at->isFuture())->toBeTrue();
})->with([
    'expired' => fn () => now()->subMinute(),
    'within a minute' => fn () => now()->addSeconds(30),
]);
