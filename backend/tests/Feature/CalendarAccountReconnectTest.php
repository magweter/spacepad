<?php

use App\Enums\AccountStatus;
use App\Enums\PermissionType;
use App\Enums\WorkspaceRole;
use App\Exceptions\CalendarAccountMismatch;
use App\Models\OutlookAccount;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\OutlookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/**
 * Signing in again for a calendar account that lost access must bring that account back, not add
 * a second one next to it: whoever in the workspace does it, and whichever workspace is open.
 */
function fakeMicrosoftSignIn(string $microsoftId, string $email): void
{
    Http::fake([
        'login.microsoftonline.com/*' => Http::response(['access_token' => 'new-token', 'refresh_token' => 'new-refresh', 'expires_in' => 3600, 'scope' => 'openid email profile User.Read Calendars.ReadWrite.Shared Calendars.Read.Shared Place.Read.All']),
        'graph.microsoft.com/v1.0/me' => Http::response(['id' => $microsoftId, 'mail' => $email, 'displayName' => 'Room admin']),
        'graph.microsoft.com/v1.0/organization' => Http::response(['value' => [['id' => 'tenant-1']]]),
    ]);
}

function brokenMicrosoftAccount(Workspace $workspace, User $owner): OutlookAccount
{
    return OutlookAccount::factory()->create([
        'user_id' => $owner->id,
        'workspace_id' => $workspace->id,
        'outlook_id' => 'ms-user-1',
        'email' => 'rooms@example.com',
        'status' => AccountStatus::ERROR,
        'permission_type' => PermissionType::WRITE,
    ]);
}

test('another member signing in with the same Microsoft account updates it instead of adding one', function () {
    $owner = User::factory()->active()->create();
    $workspace = $owner->primaryWorkspace();
    $account = brokenMicrosoftAccount($workspace, $owner);
    $colleague = User::factory()->active()->create();
    WorkspaceMember::create(['workspace_id' => $workspace->id, 'user_id' => $colleague->id, 'role' => WorkspaceRole::ADMIN]);

    fakeMicrosoftSignIn('ms-user-1', 'rooms@example.com');
    $this->actingAs($colleague);
    $result = app(OutlookService::class)->authenticateOutlookAccount('code', PermissionType::WRITE, $workspace);

    expect($result->id)->toBe($account->id)
        ->and(OutlookAccount::where('outlook_id', 'ms-user-1')->count())->toBe(1)
        ->and($result->fresh()->status)->toBe(AccountStatus::CONNECTED)
        // The account stays where it was: same workspace, same person who connected it first.
        ->and($result->fresh()->user_id)->toBe($owner->id)
        ->and($result->fresh()->token)->toBe('new-token');
});

test('signing in again updates that account in its own workspace, whichever workspace is open', function () {
    $user = User::factory()->active()->create();
    $home = $user->primaryWorkspace();
    $account = brokenMicrosoftAccount($home, $user);
    $other = Workspace::factory()->create();
    WorkspaceMember::create(['workspace_id' => $other->id, 'user_id' => $user->id, 'role' => WorkspaceRole::OWNER]);
    session(['selected_workspace_id' => $other->id]);

    $this->mock(OutlookService::class, function ($mock) use ($account, $home) {
        $mock->shouldReceive('getAuthUrl')->andReturnUsing(fn ($type, $state) => 'https://login.microsoftonline.com/?state='.$state);
        $mock->shouldReceive('authenticateOutlookAccount')->once()
            ->withArgs(fn ($code, $type, $workspace, $reconnect) => $workspace->id === $home->id && $reconnect?->id === $account->id)
            ->andReturn($account);
    });

    $this->actingAs($user)->post(route('outlook-accounts.auth'), ['permission_type' => 'write', 'reconnect' => $account->id]);
    $state = session('outlook_oauth_state');

    $this->actingAs($user)->get("/outlook-accounts/callback?code=real&state={$state}")
        ->assertSessionHas('success');
    expect(session('outlook_reconnect'))->toBeNull();
});

test('signing in again with another Microsoft account is refused and leaves the account alone', function () {
    $user = User::factory()->active()->create();
    $account = brokenMicrosoftAccount($user->primaryWorkspace(), $user);

    fakeMicrosoftSignIn('ms-someone-else', 'other@example.com');
    $this->actingAs($user);

    expect(fn () => app(OutlookService::class)->authenticateOutlookAccount('code', PermissionType::WRITE, $user->primaryWorkspace(), $account))
        ->toThrow(CalendarAccountMismatch::class, 'You signed in as other@example.com. Sign in with rooms@example.com to reconnect this account.');
    expect($account->fresh()->status)->toBe(AccountStatus::ERROR)
        ->and(OutlookAccount::whereIn('outlook_id', ['ms-user-1', 'ms-someone-else'])->count())->toBe(1);
});

test('a person outside the workspace cannot sign in again for its account', function () {
    $owner = User::factory()->active()->create();
    $account = brokenMicrosoftAccount($owner->primaryWorkspace(), $owner);
    $stranger = User::factory()->active()->create();

    $this->actingAs($stranger)->post(route('outlook-accounts.auth'), ['permission_type' => 'write', 'reconnect' => $account->id])
        ->assertForbidden();
});
