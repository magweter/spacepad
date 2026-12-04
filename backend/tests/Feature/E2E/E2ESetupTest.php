<?php

use App\Enums\DisplayStatus;
use App\Models\Calendar;
use App\Models\Display;
use App\Models\GoogleAccount;
use App\Models\OutlookAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function e2eCalendars(bool $pro = true): array
{
    $user = User::factory()->active()->create();
    $workspace = $user->primaryWorkspace();
    $workspace->update(['is_unlimited' => $pro]);
    $google = GoogleAccount::factory()->create(['user_id' => $user->id, 'workspace_id' => $workspace->id]);
    $outlook = OutlookAccount::factory()->create(['user_id' => $user->id, 'workspace_id' => $workspace->id]);
    $g = Calendar::factory()->create(['user_id' => $user->id, 'workspace_id' => $workspace->id, 'google_account_id' => $google->id, 'outlook_account_id' => null, 'name' => 'Room G']);
    $o = Calendar::factory()->create(['user_id' => $user->id, 'workspace_id' => $workspace->id, 'outlook_account_id' => $outlook->id, 'google_account_id' => null, 'name' => 'Room O']);

    return [$g, $o];
}

it('creates both displays once and reuses them on a second run', function () {
    [$g, $o] = e2eCalendars();
    $env = tempnam(sys_get_temp_dir(), 'e2e');

    $args = ['--google-calendar' => $g->id, '--outlook-calendar' => $o->id, '--env-file' => $env];
    $this->artisan('e2e:setup', $args)->assertSuccessful();
    $secret = parse_ini_file($env)['E2E_SECRET'];
    $this->artisan('e2e:setup', $args)->assertSuccessful();

    $google = Display::where('name', 'E2E Google')->sole();
    $outlook = Display::where('name', 'E2E Outlook')->sole();
    $written = parse_ini_file($env);

    expect(Display::count())->toBe(2)
        ->and($google->calendar_id)->toBe($g->id)
        ->and($outlook->calendar_id)->toBe($o->id)
        ->and($google->status)->toBe(DisplayStatus::ACTIVE)
        ->and($written['E2E_GOOGLE_DISPLAY'])->toBe($google->id)
        ->and($written['E2E_OUTLOOK_DISPLAY'])->toBe($outlook->id)
        ->and($written['E2E_DISPLAYS'])->toBe($google->id.','.$outlook->id)
        ->and(strlen($written['E2E_SECRET']))->toBeGreaterThanOrEqual(40)
        ->and($written['E2E_SECRET'])->toBe($secret)
        ->and($written['E2E_TOKEN_BACKUP'])->toBe(dirname($env).'/e2e-token-backup.json');
});

it('keeps the other lines of the env file', function () {
    [$g, $o] = e2eCalendars();
    $env = tempnam(sys_get_temp_dir(), 'e2e');
    file_put_contents($env, "APP_NAME=Spacepad\nE2E_SECRET=old\nDB_CONNECTION=sqlite\n");

    $this->artisan('e2e:setup', ['--google-calendar' => $g->id, '--outlook-calendar' => $o->id, '--env-file' => $env])
        ->assertSuccessful();

    $written = parse_ini_file($env);
    expect($written['APP_NAME'])->toBe('Spacepad')
        ->and($written['DB_CONNECTION'])->toBe('sqlite')
        ->and($written['E2E_SECRET'])->toBe('old')
        ->and(substr_count(file_get_contents($env), 'E2E_SECRET='))->toBe(1);
});

it('stops when the workspace has no Pro', function () {
    config(['settings.is_self_hosted' => false]);
    [$g, $o] = e2eCalendars(pro: false);
    $env = tempnam(sys_get_temp_dir(), 'e2e');

    $this->artisan('e2e:setup', ['--google-calendar' => $g->id, '--outlook-calendar' => $o->id, '--env-file' => $env])
        ->assertFailed();

    expect(Display::count())->toBe(0);
});

it('stops when a calendar belongs to the other provider', function () {
    [$g, $o] = e2eCalendars();
    $env = tempnam(sys_get_temp_dir(), 'e2e');

    $this->artisan('e2e:setup', ['--google-calendar' => $o->id, '--outlook-calendar' => $g->id, '--env-file' => $env])
        ->assertFailed();

    expect(Display::count())->toBe(0);
});
