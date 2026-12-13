<?php

use App\Models\Device;
use App\Models\Display;
use App\Models\User;
use App\Support\TabletAppVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['settings.is_self_hosted' => false, 'settings.tablet_app_latest_version' => null]);
    $this->user = User::factory()->active()->create();
    $this->workspace = $this->user->primaryWorkspace();
    $this->display = Display::factory()->create([
        'user_id' => $this->user->id,
        'workspace_id' => $this->workspace->id,
        'status' => 'active',
    ]);
    $this->device = Device::factory()->create([
        'user_id' => $this->user->id,
        'workspace_id' => $this->workspace->id,
        'display_id' => $this->display->id,
    ]);
});

test('a tablet request stores the app version from the header', function () {
    $this->actingAs($this->device)->withHeader('X-App-Version', '1.6.6+22')->getJson('/api/devices/me');

    expect($this->device->fresh()->app_version)->toBe('1.6.6+22');

    // A newer app replaces it.
    $this->actingAs($this->device->fresh())->withHeader('X-App-Version', '1.7.0+23')->getJson('/api/devices/me');
    expect($this->device->fresh()->app_version)->toBe('1.7.0+23');
});

test('a missing or malformed version leaves the stored one alone', function () {
    $this->device->update(['app_version' => '1.6.6+22']);

    $this->actingAs($this->device)->getJson('/api/devices/me');
    $this->actingAs($this->device)->withHeader('X-App-Version', '<script>')->getJson('/api/devices/me');

    expect($this->device->fresh()->app_version)->toBe('1.6.6+22');
});

test('versions compare by number and then by build', function () {
    expect(TabletAppVersion::compare('1.6.10', '1.6.9'))->toBe(1)
        ->and(TabletAppVersion::compare('1.6.6+21', '1.6.6+22'))->toBe(-1)
        ->and(TabletAppVersion::compare('1.6.6+22', '1.6.6+22'))->toBe(0);
});

test('a tablet behind the newest reported version shows an update in the portal', function () {
    $this->device->update(['app_version' => '1.6.5+21']);
    Device::factory()->create(['user_id' => $this->user->id, 'workspace_id' => $this->workspace->id, 'app_version' => '1.6.6+22']);

    $this->actingAs($this->user)->get(route('displays.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('displays.0.devices.0.appVersion', '1.6.5')
            ->where('displays.0.devices.0.updateAvailable', true));
});

test('the configured newest version wins over the reported ones', function () {
    config(['settings.tablet_app_latest_version' => '1.6.5+21']);

    expect(TabletAppVersion::isOutdated('1.6.5+21'))->toBeFalse()
        ->and(TabletAppVersion::isOutdated('1.6.4+20'))->toBeTrue()
        ->and(TabletAppVersion::isOutdated(null))->toBeFalse();
});

test('admins see how many tablets run each version', function () {
    $this->device->update(['app_version' => '1.6.5+21', 'last_activity_at' => now()]);
    Device::factory()->count(2)->create(['user_id' => $this->user->id, 'workspace_id' => $this->workspace->id, 'app_version' => '1.6.6+22', 'last_activity_at' => now()]);
    Device::factory()->create(['user_id' => $this->user->id, 'workspace_id' => $this->workspace->id, 'app_version' => null, 'last_activity_at' => now()->subMonth()]);
    $admin = User::factory()->active()->create(['is_admin' => true]);

    $this->actingAs($admin)->get(route('admin.tablets.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Admin/Tablets')
            ->where('versions.0.label', '1.6.6')
            ->where('versions.0.tablets', 2)
            ->where('versions.0.latest', true)
            ->where('versions.1.label', '1.6.5')
            ->where('versions.2.label', 'Not reported')
            ->where('versions.2.active', 0)
            ->where('summary.tablets', 4)
            ->where('summary.active', 3)
            ->where('summary.onLatest', 2));
});

test('only admins see the tablet versions', function () {
    $this->actingAs($this->user)->get(route('admin.tablets.index'))->assertForbidden();
});

test('a paused display answers with a code the app can recognise, and the room name', function () {
    $this->display->update(['status' => 'deactivated', 'paused_for_plan' => true]);

    $this->actingAs($this->device)->getJson("/api/displays/{$this->display->id}/data")
        ->assertStatus(400)
        ->assertJson(['error_code' => 'display_paused', 'display' => ['name' => $this->display->display_name ?: $this->display->name]]);
});

test('other errors carry no code', function () {
    $this->actingAs($this->device)->getJson('/api/displays/does-not-exist/data')
        ->assertStatus(404)
        ->assertJsonMissingPath('error_code');
});
