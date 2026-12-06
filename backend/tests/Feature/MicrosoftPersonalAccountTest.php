<?php

use App\Enums\PermissionType;
use App\Exceptions\MicrosoftPersonalAccount;
use App\Models\OutlookAccount;
use App\Models\User;
use App\Services\OutlookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/**
 * Personal Microsoft accounts (Outlook.com, Hotmail) get none of the ".Shared" calendar scopes
 * Spacepad asks work accounts for, so they sign in once more with Calendars.Read(Write). Work
 * accounts keep their scopes, so a tenant that approved Spacepad is not asked anything new.
 */
function fakeMicrosoftToken(string $grantedScope): void
{
    Http::fake([
        'login.microsoftonline.com/*' => Http::response(['access_token' => 'token', 'refresh_token' => 'refresh', 'expires_in' => 3600, 'scope' => $grantedScope]),
        'graph.microsoft.com/v1.0/me' => Http::response(['id' => 'msa-1', 'mail' => 'someone@outlook.com', 'displayName' => 'Someone']),
        'graph.microsoft.com/v1.0/organization' => Http::response(['value' => []]),
    ]);
}

test('a personal account signed in with the work scopes is asked to sign in again', function () {
    $user = User::factory()->active()->create();
    fakeMicrosoftToken('openid email profile User.Read');
    $this->actingAs($user);

    expect(fn () => app(OutlookService::class)->authenticateOutlookAccount('code', PermissionType::READ, $user->primaryWorkspace()))
        ->toThrow(MicrosoftPersonalAccount::class);
    expect(OutlookAccount::where('outlook_id', 'msa-1')->exists())->toBeFalse();
});

test('a personal account signed in with the personal scopes is saved with them', function () {
    $user = User::factory()->active()->create();
    fakeMicrosoftToken('openid email profile User.Read Calendars.Read');
    $this->actingAs($user);

    $account = app(OutlookService::class)->authenticateOutlookAccount('code', PermissionType::READ, $user->primaryWorkspace(), personal: true);

    expect($account->oauth_scopes)->toBe(OutlookService::OAUTH_SCOPES_PERSONAL_READ);
});

test('a work account keeps the work scopes', function () {
    $user = User::factory()->active()->create();
    fakeMicrosoftToken('openid email profile User.Read Calendars.Read.Shared Place.Read.All');
    $this->actingAs($user);

    $account = app(OutlookService::class)->authenticateOutlookAccount('code', PermissionType::READ, $user->primaryWorkspace());

    expect($account->oauth_scopes)->toBeNull();
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'oauth2/v2.0/token') && $r['scope'] === OutlookService::OAUTH_SCOPES_READ);
});

test('the callback sends a personal account back to Microsoft with the personal scopes', function () {
    $user = User::factory()->active()->create();
    fakeMicrosoftToken('openid email profile User.Read');

    $this->actingAs($user)->post(route('outlook-accounts.auth'), ['permission_type' => 'write']);
    $state = session('outlook_oauth_state');

    $response = $this->actingAs($user)->get("/outlook-accounts/callback?code=first&state={$state}");

    $response->assertRedirect();
    $location = $response->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    expect($location)->toStartWith('https://login.microsoftonline.com/')
        ->and($query['scope'])->toBe(OutlookService::OAUTH_SCOPES_PERSONAL_WRITE)
        ->and($query['state'])->toBe(session('outlook_oauth_state'))
        ->and(session('outlook_personal'))->toBeTrue()
        ->and(session('outlook_permission_type'))->toBe('write');

    // The second callback exchanges the code with the personal scopes and saves the account.
    fakeMicrosoftToken('openid email profile User.Read Calendars.ReadWrite');
    $this->actingAs($user)->get("/outlook-accounts/callback?code=second&state={$query['state']}")
        ->assertSessionHas('success');

    expect(OutlookAccount::where('outlook_id', 'msa-1')->sole()->oauth_scopes)->toBe(OutlookService::OAUTH_SCOPES_PERSONAL_WRITE)
        ->and(session('outlook_personal'))->toBeNull();
});

test('a token refresh asks for the scopes the account signed in with', function (?string $stored, string $expected) {
    $account = OutlookAccount::factory()->create([
        'permission_type' => PermissionType::READ,
        'oauth_scopes' => $stored,
        'token_expires_at' => now()->subMinute(),
    ]);
    Http::fake([
        'login.microsoftonline.com/*' => Http::response(['access_token' => 'fresh', 'expires_in' => 3600]),
        'graph.microsoft.com/*' => Http::response(['value' => []]),
    ]);

    app(OutlookService::class)->fetchCalendars($account);

    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'oauth2/v2.0/token') && $r['scope'] === $expected);
})->with([
    'work account' => [null, OutlookService::OAUTH_SCOPES_READ],
    'personal account' => [OutlookService::OAUTH_SCOPES_PERSONAL_READ, OutlookService::OAUTH_SCOPES_PERSONAL_READ],
]);

test('an outlook account whose calendars are refused is asked to sign in again', function () {
    $user = User::factory()->active()->create();
    $account = OutlookAccount::factory()->create(['user_id' => $user->id, 'workspace_id' => $user->primaryWorkspace()->id, 'token_expires_at' => now()->addHour()]);
    Http::fake([
        'graph.microsoft.com/v1.0/places/*' => Http::response(['error' => ['code' => 'BadRequest']], 400),
        'graph.microsoft.com/v1.0/me/calendars' => Http::response(['error' => ['code' => 'ErrorAccessDenied']], 403),
    ]);

    $this->actingAs($user)
        ->getJson(route('setup.first-display.resources', ['provider' => 'outlook', 'account' => $account->id]))
        ->assertOk()
        ->assertJsonPath('error', 'We could not load your rooms and calendars. Try again, or reconnect the account.');
});
