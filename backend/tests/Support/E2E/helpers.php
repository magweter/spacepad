<?php

namespace Tests\Support\E2E;

use App\Models\Calendar;
use App\Models\Display;
use App\Models\GoogleAccount;
use App\Models\User;

function e2eDisplay(): Display
{
    $user = User::factory()->active()->create();
    $workspace = $user->primaryWorkspace();
    $account = GoogleAccount::factory()->create(['user_id' => $user->id, 'workspace_id' => $workspace->id]);
    $calendar = Calendar::factory()->create(['user_id' => $user->id, 'workspace_id' => $workspace->id, 'google_account_id' => $account->id, 'outlook_account_id' => null]);

    return Display::factory()->create(['user_id' => $user->id, 'workspace_id' => $workspace->id, 'calendar_id' => $calendar->id]);
}
