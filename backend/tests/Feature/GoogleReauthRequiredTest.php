<?php

use App\Enums\AccountStatus;
use App\Enums\PermissionType;
use App\Exceptions\CalendarReauthRequired;
use App\Models\GoogleAccount;
use App\Models\User;
use App\Services\GoogleService;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * A GoogleService whose HTTP calls are answered from the given responses, in order.
 */
function googleServiceAnswering(Response ...$responses): GoogleService
{
    // Set here, not read from the environment: CI runs on .env.example, which has no
    // Google client, and an empty redirect URI makes the token request an invalid URL.
    config([
        'services.google.client_id' => 'test-client-id',
        'services.google.client_secret' => 'test-client-secret',
        'services.google.calendar_redirect' => 'https://spacepad.test/google-accounts/callback',
    ]);

    $service = new GoogleService;
    $client = (fn () => $this->client)->call($service);
    $client->setHttpClient(new GuzzleClient(['handler' => HandlerStack::create(new MockHandler($responses)), 'http_errors' => false]));

    return $service;
}

function googleJson(int $status, array $body): Response
{
    return new Response($status, ['Content-Type' => 'application/json'], json_encode($body));
}

/**
 * SPACEPAD-4J: Google's consent screen lets people untick the calendar permission.
 */
test('a google sign-in without the calendar permission is refused before the account is saved', function () {
    $user = User::factory()->active()->create();
    $this->actingAs($user);

    $service = googleServiceAnswering(googleJson(200, [
        'access_token' => 'token',
        'refresh_token' => 'refresh',
        'expires_in' => 3600,
        'scope' => 'openid https://www.googleapis.com/auth/userinfo.email https://www.googleapis.com/auth/userinfo.profile',
    ]));

    expect(fn () => $service->authenticateGoogleAccount('code', PermissionType::READ, null, $user->getSelectedWorkspace()))
        ->toThrow(CalendarReauthRequired::class);

    expect(GoogleAccount::count())->toBe(0);
});

test('the granted scopes are checked against the permission asked for', function () {
    $read = 'https://www.googleapis.com/auth/calendar.events.readonly https://www.googleapis.com/auth/calendar.readonly';
    $write = 'https://www.googleapis.com/auth/calendar.events https://www.googleapis.com/auth/calendar.readonly';

    expect(GoogleService::grantsCalendarScopes($read, PermissionType::READ))->toBeTrue()
        ->and(GoogleService::grantsCalendarScopes($read, PermissionType::WRITE))->toBeFalse()
        ->and(GoogleService::grantsCalendarScopes($write, PermissionType::WRITE))->toBeTrue()
        ->and(GoogleService::grantsCalendarScopes('https://www.googleapis.com/auth/calendar.readonly', PermissionType::READ))->toBeFalse();
});

test('a connected account without the calendar permission asks to sign in again', function () {
    // A token that is still valid, so the only call is the calendar list.
    $account = GoogleAccount::factory()->create([
        'token' => json_encode(['access_token' => 'token', 'expires_in' => 3600, 'created' => time()]),
    ]);

    $service = googleServiceAnswering(googleJson(403, ['error' => [
        'code' => 403,
        'message' => 'Request had insufficient authentication scopes.',
        'errors' => [['message' => 'Insufficient Permission', 'domain' => 'global', 'reason' => 'insufficientPermissions']],
        'status' => 'PERMISSION_DENIED',
        'details' => [['@type' => 'type.googleapis.com/google.rpc.ErrorInfo', 'reason' => 'ACCESS_TOKEN_SCOPE_INSUFFICIENT']],
    ]]));

    expect(fn () => $service->fetchCalendars($account))
        ->toThrow(CalendarReauthRequired::class, 'Sign in again and allow access to your calendars.');
});

/**
 * SPACEPAD-4M: a refresh token Google revoked marks the account and asks to sign in again.
 */
test('a revoked refresh token marks the account and asks to sign in again', function () {
    $account = GoogleAccount::factory()->create([
        'token' => 'old-token',
        'token_expires_at' => now()->subHour(),
    ]);

    $service = googleServiceAnswering(googleJson(400, ['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.']));

    expect(fn () => $service->fetchCalendars($account))->toThrow(CalendarReauthRequired::class);
    expect($account->fresh()->status)->toBe(AccountStatus::ERROR);
});

test('the room step shows the sign-in message and reports nothing', function () {
    $user = User::factory()->active()->create();
    $account = GoogleAccount::factory()->create(['user_id' => $user->id]);

    $this->mock(GoogleService::class, function ($mock) {
        $mock->shouldReceive('fetchRooms')->andReturn([]);
        $mock->shouldReceive('fetchCalendars')->andThrow(CalendarReauthRequired::missingScopes());
    });
    $this->mock(ExceptionHandler::class)->shouldNotReceive('report');

    $this->actingAs($user)
        ->getJson(route('setup.first-display.resources', ['provider' => 'google', 'account' => $account->id]))
        ->assertOk()
        ->assertJson(['rooms' => [], 'calendars' => [], 'error' => CalendarReauthRequired::missingScopes()->getMessage()]);
});

test('a reauth exception is not sent to sentry', function () {
    expect(app(ExceptionHandler::class)->shouldReport(CalendarReauthRequired::revoked()))->toBeFalse();
});
