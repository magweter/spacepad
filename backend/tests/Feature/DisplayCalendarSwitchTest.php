<?php

use App\Models\CalDAVAccount;
use App\Models\Calendar;
use App\Models\Display;
use App\Models\EventSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    // A free workspace: switching the calendar is part of Edit, which is not Pro.
    $this->user = User::factory()->active()->create();
    $this->workspace = $this->user->primaryWorkspace();
    session()->put('selected_workspace_id', $this->workspace->id);

    $this->account = CalDAVAccount::factory()->create(['user_id' => $this->user->id, 'workspace_id' => $this->workspace->id]);
    $this->old = Calendar::factory()->create(['workspace_id' => $this->workspace->id, 'caldav_account_id' => $this->account->id, 'calendar_id' => 'old-cal', 'name' => 'Old']);
    $this->display = Display::factory()->create(['workspace_id' => $this->workspace->id, 'calendar_id' => $this->old->id, 'last_sync_at' => now()]);
});

test('the edit window lists the workspace accounts and where to connect another one', function () {
    $this->actingAs($this->user)
        ->getJson(route('displays.calendar.options', $this->display))
        ->assertOk()
        ->assertJsonFragment(['id' => $this->account->id, 'provider' => 'caldav'])
        ->assertJsonPath('urls.update', route('displays.calendar.update', $this->display))
        ->assertJsonPath('urls.connect', route('calendars.index'));
});

test('a display can be switched to another calendar of the workspace', function () {
    EventSubscription::factory()->create(['display_id' => $this->display->id]);

    $this->actingAs($this->user)
        ->from(route('displays.index'))
        ->put(route('displays.calendar.update', $this->display), [
            'provider' => 'caldav', 'account' => $this->account->id, 'calendar' => 'new-cal,Boardroom',
        ])
        ->assertRedirect(route('displays.index'))
        ->assertSessionHas('success');

    $this->display->refresh();
    expect($this->display->calendar->calendar_id)->toBe('new-cal')
        ->and($this->display->calendar->name)->toBe('Boardroom')
        ->and($this->display->last_sync_at)->toBeNull()
        ->and($this->display->eventSubscriptions()->count())->toBe(0)
        // The old calendar is gone once no display uses it.
        ->and(Calendar::find($this->old->id))->toBeNull();
});

test('an account of another workspace cannot be used', function () {
    $other = User::factory()->active()->create();
    $foreign = CalDAVAccount::factory()->create(['user_id' => $other->id, 'workspace_id' => $other->primaryWorkspace()->id]);

    $this->actingAs($this->user)
        ->put(route('displays.calendar.update', $this->display), ['provider' => 'caldav', 'account' => $foreign->id, 'calendar' => 'x,X'])
        ->assertForbidden();

    expect($this->display->fresh()->calendar_id)->toBe($this->old->id);
});

test('a room or calendar must be picked', function () {
    $this->actingAs($this->user)
        ->put(route('displays.calendar.update', $this->display), ['provider' => 'caldav', 'account' => $this->account->id])
        ->assertSessionHasErrors(['room', 'calendar']);
});

// The Edit details window opens on the Displays page, the overview and Customize. Saving it, names
// or calendar, must land back on the page it was opened from, never on another one.
test('saving Edit details returns to the page it was opened from', function (string $page) {
    $from = $page === 'displays.configure' ? route($page, $this->display) : route($page);

    $this->actingAs($this->user)->from($from)
        ->put(route('displays.update', $this->display), ['name' => 'Renamed', 'display_name' => 'Room'])
        ->assertRedirect($from);

    $this->actingAs($this->user)->from($from)
        ->put(route('displays.calendar.update', $this->display), [
            'provider' => 'caldav', 'account' => $this->account->id, 'calendar' => 'new-cal,Boardroom',
        ])
        ->assertRedirect($from);
})->with(['displays.index', 'dashboard', 'displays.configure']);
