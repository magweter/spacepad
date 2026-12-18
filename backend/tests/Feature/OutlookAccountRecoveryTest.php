<?php

use App\Enums\AccountStatus;
use App\Models\OutlookAccount;
use App\Services\OutlookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/**
 * An Outlook account is marked as needing a new sign-in when a token refresh fails with an error
 * Microsoft calls permanent. Requests keep trying it, though, and a refresh that works again shows
 * the sign-in is fine: the account must then stop saying it needs one, or the portal keeps telling
 * the customer their rooms show no meetings while the tablets load them.
 */
test('a token refresh that works again brings an account in error back', function () {
    $account = OutlookAccount::factory()->create([
        'status' => AccountStatus::ERROR,
        'token_expires_at' => now()->subMinute(),
    ]);

    Http::fake([
        'login.microsoftonline.com/*' => Http::response(['access_token' => 'fresh', 'refresh_token' => 'fresh-refresh', 'expires_in' => 3600]),
        'graph.microsoft.com/*' => Http::response(['value' => []]),
    ]);

    app(OutlookService::class)->fetchEventsByUser($account, 'room@example.com', now()->startOfDay(), now()->endOfDay());

    expect($account->fresh()->status)->toBe(AccountStatus::CONNECTED);
});

test('a refresh that fails for good still marks the account', function () {
    $account = OutlookAccount::factory()->create(['token_expires_at' => now()->subMinute()]);

    Http::fake([
        'login.microsoftonline.com/*' => Http::response(['error' => 'invalid_grant', 'error_description' => 'revoked'], 400),
    ]);

    expect(fn () => app(OutlookService::class)->fetchEventsByUser($account, 'room@example.com', now()->startOfDay(), now()->endOfDay()))
        ->toThrow(Exception::class);

    expect($account->fresh()->status)->toBe(AccountStatus::ERROR);
});
