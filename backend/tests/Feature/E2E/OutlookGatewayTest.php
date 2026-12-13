<?php

use App\E2E\OutlookGateway;
use App\Models\Calendar;
use App\Models\Display;
use App\Models\OutlookAccount;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

it('reads a room mailbox the way the product does, through the room user', function () {
    $user = User::factory()->active()->create();
    $workspace = $user->primaryWorkspace();
    $account = OutlookAccount::factory()->create(['user_id' => $user->id, 'workspace_id' => $workspace->id, 'token_expires_at' => now()->addHour()]);
    $calendar = Calendar::factory()->create(['user_id' => $user->id, 'workspace_id' => $workspace->id, 'outlook_account_id' => $account->id, 'google_account_id' => null, 'calendar_id' => 'room@example.test']);
    Room::factory()->create(['user_id' => $user->id, 'workspace_id' => $workspace->id, 'calendar_id' => $calendar->id, 'email_address' => 'room@example.test']);
    $display = Display::factory()->create(['user_id' => $user->id, 'workspace_id' => $workspace->id, 'calendar_id' => $calendar->id]);

    Http::fake([
        'graph.microsoft.com/v1.0/users/room@example.test/calendarview*' => Http::response(['value' => [[
            'id' => 'r1', 'subject' => 'E2E-x', 'isAllDay' => false,
            'start' => ['dateTime' => '2026-12-04T13:00:00.0000000', 'timeZone' => 'UTC'],
            'end' => ['dateTime' => '2026-12-04T13:30:00.0000000', 'timeZone' => 'UTC'],
        ]]]),
        'graph.microsoft.com/*' => Http::response(['error' => ['code' => 'ErrorInvalidIdMalformed']], 400),
    ]);

    $events = app(OutlookGateway::class)->list($display->fresh('calendar'), now(), now()->addHour());

    expect($events)->toBe([[
        'id' => 'r1', 'title' => 'E2E-x', 'start' => '2026-12-04T13:00:00+00:00', 'end' => '2026-12-04T13:30:00+00:00', 'allDay' => false,
    ]]);
});
