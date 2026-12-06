<?php

use App\E2E\GoogleGateway;
use App\E2E\OutlookGateway;
use App\Enums\AccountStatus;
use App\Enums\DisplayStatus;
use App\Enums\EventSource;
use App\Enums\EventStatus;
use App\Helpers\DisplaySettings;
use App\Models\Device;
use App\Models\Display;
use App\Models\Event;
use App\Models\GoogleAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\E2E\FakeProviderGateway;

use function Tests\Support\E2E\e2eDisplay;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Keep maintenance mode in memory, so the suite never takes a running stage down.
    config(['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'array']);
    app()->detectEnvironment(fn () => 'local');
    $this->display = e2eDisplay();
    $this->backup = sys_get_temp_dir().'/e2e-token-backup-'.uniqid().'.json';
    config(['e2e.secret' => 's', 'e2e.displays' => [$this->display->id], 'e2e.token_backup' => $this->backup]);
    $this->gateway = new FakeProviderGateway;
    app()->instance(GoogleGateway::class, $this->gateway);
    app()->instance(OutlookGateway::class, $this->gateway);
    $this->h = ['X-E2E-Secret' => 's'];
    $this->base = "/e2e/displays/{$this->display->id}";
    $this->account = GoogleAccount::find($this->display->calendar->google_account_id);
    $this->raw = fn () => (array) DB::table('google_accounts')->where('id', $this->account->id)->first(['token', 'refresh_token', 'token_expires_at', 'status']);
});

afterEach(function () {
    @unlink($this->backup);
});

it('breaks and restores the token byte for byte', function () {
    $before = ($this->raw)();

    $this->postJson("{$this->base}/break-token", [], $this->h)->assertOk();
    $broken = $this->account->fresh();
    $this->postJson("{$this->base}/restore-token", [], $this->h)->assertOk();

    expect($broken->refresh_token)->toBe('e2e-invalid')
        ->and($broken->token_expires_at->isPast())->toBeTrue()
        ->and(($this->raw)())->toBe($before)
        ->and(file_exists($this->backup))->toBeFalse();
});

it('does not overwrite the backup when breaking twice', function () {
    $before = ($this->raw)();

    $this->postJson("{$this->base}/break-token", [], $this->h)->assertOk();
    $this->postJson("{$this->base}/break-token", [], $this->h)->assertOk();
    $this->postJson("{$this->base}/restore-token", [], $this->h)->assertOk();

    expect(($this->raw)())->toBe($before);
});

it('restores a token from a backup left by an aborted run', function () {
    $before = ($this->raw)();
    $this->postJson("{$this->base}/break-token", [], $this->h)->assertOk();
    $this->account->fresh()->update(['status' => AccountStatus::ERROR]);

    $this->postJson('/e2e/cleanup', [], $this->h)->assertOk();

    expect(($this->raw)())->toBe($before)
        ->and(file_exists($this->backup))->toBeFalse();
});

it('keeps fixture routes reachable during maintenance', function () {
    $this->postJson('/e2e/maintenance/on', [], $this->h)->assertOk();

    $this->getJson('/api/displays')->assertStatus(503);
    $this->getJson('/e2e/ping', $this->h)->assertOk();

    $this->postJson('/e2e/maintenance/off', [], $this->h)->assertOk();
    expect(app()->isDownForMaintenance())->toBeFalse();
});

it('brings the app up when cleanup finds it in maintenance', function () {
    $this->postJson('/e2e/maintenance/on', [], $this->h)->assertOk();

    $this->postJson('/e2e/cleanup', [], $this->h)->assertOk();

    expect(app()->isDownForMaintenance())->toBeFalse();
});

it('deletes only E2E- meetings', function () {
    $this->gateway->own['a'] = ['id' => 'a', 'title' => 'E2E-r-1', 'start' => '', 'end' => '', 'allDay' => false];
    $this->gateway->own['b'] = ['id' => 'b', 'title' => 'Real', 'start' => '', 'end' => '', 'allDay' => false];

    $this->postJson('/e2e/cleanup', [], $this->h)->assertOk()->assertJsonPath('deleted', 1);

    expect(array_keys($this->gateway->own))->toBe(['b']);
});

it('restores settings, unpauses and removes devices paired to the E2E displays', function () {
    $this->display->update(['status' => DisplayStatus::ACTIVE]);
    DisplaySettings::setBookingEnabled($this->display, true);
    $this->putJson("{$this->base}/settings", ['booking' => false], $this->h)->assertOk();
    $this->postJson("{$this->base}/pause", [], $this->h)->assertOk();
    Device::factory()->create(['display_id' => $this->display->id, 'user_id' => $this->display->user_id, 'workspace_id' => $this->display->workspace_id]);
    $other = Device::factory()->create();

    $this->postJson('/e2e/cleanup', [], $this->h)->assertOk();

    $d = Display::find($this->display->id);
    expect($d->status)->toBe(DisplayStatus::ACTIVE)
        ->and(DisplaySettings::isBookingEnabled($d))->toBeTrue()
        ->and(Device::pluck('id')->all())->toBe([$other->id]);
});

it('is safe to run twice', function () {
    $this->postJson('/e2e/cleanup', [], $this->h)->assertOk();
    $this->postJson('/e2e/cleanup', [], $this->h)->assertOk()->assertJsonPath('errors', []);
});

it('cancels bookings made through Spacepad on the E2E displays, whatever their title', function () {
    $this->gateway->own['x1'] = ['id' => 'x1', 'title' => 'Reserved', 'start' => '', 'end' => '', 'allDay' => false];
    $this->gateway->own['real'] = ['id' => 'real', 'title' => 'Board meeting', 'start' => '', 'end' => '', 'allDay' => false];
    Event::create([
        'display_id' => $this->display->id, 'user_id' => $this->display->user_id, 'calendar_id' => $this->display->calendar_id,
        'external_id' => 'x1', 'status' => EventStatus::CONFIRMED, 'source' => EventSource::GOOGLE,
        'start' => now(), 'end' => now()->addMinutes(15), 'summary' => 'Reserved', 'timezone' => 'UTC',
    ]);

    $this->postJson('/e2e/cleanup', [], $this->h)->assertOk();

    expect(array_keys($this->gateway->own))->toBe(['real'])
        ->and(Event::where('display_id', $this->display->id)->count())->toBe(0);
});
