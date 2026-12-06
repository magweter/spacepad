<?php

use App\Enums\GoogleBookingMethod;
use App\Enums\PermissionType;
use App\Exceptions\CalendarAccountMismatch;
use App\Models\GoogleAccount;
use App\Models\User;
use App\Services\GoogleService;
use App\Services\OutlookService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Connecting a calendar from the display setup always comes back to the setup: after a sign-in
 * that worked, one that failed, and for a Google Workspace account with booking, whose booking
 * method is otherwise asked on the Calendars page.
 */
function startGoogleFromSetup(User $user, array $setup = ['onboarding' => 1, 'new' => 1, 'step' => 'room']): string
{
    test()->actingAs($user)->post(route('google-accounts.auth'), ['permission_type' => 'write'] + $setup);

    return session('google_oauth_state');
}

function mockGoogleSignIn(?GoogleAccount $account, ?Throwable $throws = null): void
{
    test()->mock(GoogleService::class, function ($mock) use ($account, $throws) {
        $mock->shouldReceive('getAuthUrl')->andReturnUsing(fn ($type, $state) => 'https://accounts.google.com/?state='.$state);
        $expectation = $mock->shouldReceive('authenticateGoogleAccount');
        $throws ? $expectation->andThrow($throws) : $expectation->andReturn($account);
    });
}

test('a google workspace account with booking returns to the room step', function () {
    $user = User::factory()->active()->create();
    $account = GoogleAccount::factory()->create([
        'user_id' => $user->id, 'workspace_id' => $user->primaryWorkspace()->id,
        'hosted_domain' => 'example.com', 'permission_type' => PermissionType::WRITE, 'booking_method' => null,
    ]);
    mockGoogleSignIn($account);

    $state = startGoogleFromSetup($user);

    $this->actingAs($user)->get("/google-accounts/callback?code=c&state={$state}")
        ->assertRedirect(route('setup.first-display', ['step' => 'room', 'new' => 1, 'account' => $account->id]))
        ->assertSessionHas('success');
    expect($account->fresh()->booking_method)->toBe(GoogleBookingMethod::USER_ACCOUNT);
});

test('outside the setup a google workspace account with booking still asks for the booking method', function () {
    $user = User::factory()->active()->create();
    $account = GoogleAccount::factory()->create([
        'user_id' => $user->id, 'workspace_id' => $user->primaryWorkspace()->id,
        'hosted_domain' => 'example.com', 'permission_type' => PermissionType::WRITE, 'booking_method' => null,
    ]);
    mockGoogleSignIn($account);

    $state = startGoogleFromSetup($user, []);

    $this->actingAs($user)->get("/google-accounts/callback?code=c&state={$state}")
        ->assertRedirect(route('calendars.index'))
        ->assertSessionHas('open-google-booking-method-modal', $account->id);
});

test('a cancelled google sign-in returns to the step it started from', function (array $setup, array $expected) {
    $user = User::factory()->active()->create();
    mockGoogleSignIn(null);

    startGoogleFromSetup($user, $setup);

    $this->actingAs($user)->get('/google-accounts/callback?error=access_denied')
        ->assertRedirect(route('setup.first-display', $expected))
        ->assertSessionHas('error');
})->with([
    'room step, adding a display' => [['onboarding' => 1, 'new' => 1, 'step' => 'room'], ['step' => 'room', 'new' => 1]],
    'calendar step, first display' => [['onboarding' => 1, 'step' => 'calendar'], ['step' => 'calendar']],
]);

test('a google sign-in that cannot be verified returns to the setup', function () {
    $user = User::factory()->active()->create();
    mockGoogleSignIn(null);

    startGoogleFromSetup($user);

    $this->actingAs($user)->get('/google-accounts/callback?code=c&state=wrong')
        ->assertRedirect(route('setup.first-display', ['step' => 'room', 'new' => 1]))
        ->assertSessionHas('error');
});

test('signing in again with another google account returns to the setup', function () {
    $user = User::factory()->active()->create();
    mockGoogleSignIn(null, CalendarAccountMismatch::for('rooms@example.com', 'other@example.com'));

    $state = startGoogleFromSetup($user);

    $this->actingAs($user)->get("/google-accounts/callback?code=c&state={$state}")
        ->assertRedirect(route('setup.first-display', ['step' => 'room', 'new' => 1]))
        ->assertSessionHas('error');
});

test('a microsoft sign-in that fails returns to the step it started from', function () {
    $user = User::factory()->active()->create();
    $this->mock(OutlookService::class, function ($mock) {
        $mock->shouldReceive('getAuthUrl')->andReturnUsing(fn ($type, $state) => 'https://login.microsoftonline.com/?state='.$state);
        $mock->shouldReceive('authenticateOutlookAccount')->andThrow(CalendarAccountMismatch::for('rooms@example.com', 'other@example.com'));
    });

    $this->actingAs($user)->post(route('outlook-accounts.auth'), ['permission_type' => 'read', 'onboarding' => 1, 'step' => 'room']);
    $state = session('outlook_oauth_state');

    $this->actingAs($user)->get("/outlook-accounts/callback?code=c&state={$state}")
        ->assertRedirect(route('setup.first-display', ['step' => 'room']))
        ->assertSessionHas('error');
});
