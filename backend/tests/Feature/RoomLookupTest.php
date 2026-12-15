<?php

use App\Models\OutlookAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->active()->unlimited()->create();
    $this->workspace = $this->user->primaryWorkspace();
    session()->put('selected_workspace_id', $this->workspace->id);

    $this->account = OutlookAccount::factory()->create([
        'user_id' => $this->user->id,
        'workspace_id' => $this->workspace->id,
    ]);
});

function lookupRoom(string $email)
{
    return test()->actingAs(test()->user)
        ->getJson(route('setup.first-display.room-lookup', ['account' => test()->account->id, 'email' => $email]));
}

test('a room hidden from the address book is found by its email address', function () {
    Http::fake([
        'login.microsoftonline.com/*' => Http::response(['access_token' => 'app-token', 'expires_in' => 3600]),
        'graph.microsoft.com/v1.0/users/*/calendarview*' => Http::response(['value' => []]),
        'graph.microsoft.com/v1.0/users/*/calendar*' => Http::response([
            'owner' => ['name' => 'Rum Aniara', 'address' => 'Rum-Aniara_6p@varmdo.se'],
        ]),
    ]);

    lookupRoom('rum-aniara_6p@varmdo.se')
        ->assertOk()
        ->assertJson([
            'room' => ['id' => 'Rum-Aniara_6p@varmdo.se', 'name' => 'Rum Aniara', 'detail' => 'Rum-Aniara_6p@varmdo.se'],
            'error' => null,
        ]);
});

test('without an owner name the room is named after its address', function () {
    Http::fake([
        'login.microsoftonline.com/*' => Http::response(['access_token' => 'app-token', 'expires_in' => 3600]),
        'graph.microsoft.com/v1.0/users/*/calendarview*' => Http::response(['value' => []]),
        'graph.microsoft.com/v1.0/users/*/calendar*' => Http::response(['error' => ['code' => 'ErrorAccessDenied']], 403),
    ]);

    lookupRoom('room-7@example.com')
        ->assertOk()
        ->assertJsonPath('room.id', 'room-7@example.com')
        ->assertJsonPath('room.name', 'room-7');
});

test('an address Microsoft 365 does not know says so', function () {
    Http::fake([
        'login.microsoftonline.com/*' => Http::response(['access_token' => 'app-token', 'expires_in' => 3600]),
        'graph.microsoft.com/*' => Http::response(['error' => ['code' => 'ErrorItemNotFound', 'message' => 'Not found']], 404),
    ]);

    lookupRoom('nobody@example.com')
        ->assertOk()
        ->assertJsonPath('room', null)
        ->assertJsonPath('error', 'We could not find nobody@example.com in Microsoft 365. Check the address.');
});

test('a room Spacepad cannot read asks for access', function () {
    Http::fake([
        'login.microsoftonline.com/*' => Http::response(['access_token' => 'app-token', 'expires_in' => 3600]),
        'graph.microsoft.com/*' => Http::response(['error' => ['code' => 'ErrorAccessDenied', 'message' => 'Access is denied']], 403),
    ]);

    lookupRoom('locked@example.com')
        ->assertOk()
        ->assertJsonPath('room', null)
        ->assertJsonPath('error', fn ($error) => str_contains($error, 'cannot read its calendar'));
});

test('an invalid address is refused before asking Microsoft', function () {
    Http::fake();

    lookupRoom('not-an-address')->assertUnprocessable()->assertJsonValidationErrors('email');

    Http::assertNothingSent();
});

test('an account of another workspace cannot be used to look up rooms', function () {
    Http::fake();
    $other = OutlookAccount::factory()->create();

    $this->actingAs($this->user)
        ->getJson(route('setup.first-display.room-lookup', ['account' => $other->id, 'email' => 'room@example.com']))
        ->assertForbidden();

    Http::assertNothingSent();
});
