<?php

use App\Enums\DisplayStatus;
use App\Helpers\DisplaySettings;
use App\Helpers\DisplaySettingSections;
use App\Helpers\ProfileSettings;
use App\Models\Device;
use App\Models\Display;
use App\Models\DisplayProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->active()->unlimited()->create(); // Pro
    $this->workspace = $this->user->primaryWorkspace();
    session()->put('selected_workspace_id', $this->workspace->id);

    $this->display = Display::factory()->create([
        'workspace_id' => $this->workspace->id,
        'user_id' => $this->user->id,
        'status' => DisplayStatus::ACTIVE,
    ]);
});

test('the LED strips stay untouched until someone asks for them', function () {
    expect(DisplaySettings::isLedEnabled($this->display))->toBeFalse();
});

test('the setting survives a round trip through the display section', function () {
    $this->actingAs($this->user)
        ->put(route('displays.section.update', [
            'display' => $this->display,
            'section' => DisplaySettingSections::DISPLAY,
        ]), ['timeline_widget_mode' => 'none', 'led_enabled' => '1'])
        ->assertRedirect(route('displays.configure', $this->display));

    expect(DisplaySettings::isLedEnabled($this->display->fresh()))->toBeTrue();

    // Section saves post every checkbox in the section; an unchecked box simply stays away.
    $this->actingAs($this->user)
        ->put(route('displays.section.update', [
            'display' => $this->display,
            'section' => DisplaySettingSections::DISPLAY,
        ]), ['timeline_widget_mode' => 'none']);

    expect(DisplaySettings::isLedEnabled($this->display->fresh()))->toBeFalse();
});

test('a profile can turn the LED strips on for every display that follows it', function () {
    $profile = DisplayProfile::factory()->create([
        'workspace_id' => $this->workspace->id,
        'name' => 'Philips screens',
    ]);
    ProfileSettings::set($profile, 'led_enabled', true, 'boolean');

    $this->display->update(['display_profile_id' => $profile->id]);

    expect(DisplaySettings::isLedEnabled($this->display->fresh()))->toBeTrue();
});

test('the setting reaches the tablet', function () {
    DisplaySettings::setLedEnabled($this->display, true);

    $device = Device::factory()->create([
        'user_id' => $this->user->id,
        'workspace_id' => $this->workspace->id,
        'display_id' => $this->display->id,
    ]);

    $settings = $this->actingAs($device)->getJson('/api/displays')->assertOk()->json('data.0.settings');

    expect($settings['led_enabled'])->toBeTrue();
});

test('an empty LED password falls back to the profile and then to the factory default', function () {
    $section = route('displays.section.update', [
        'display' => $this->display,
        'section' => DisplaySettingSections::DISPLAY,
    ]);

    $this->actingAs($this->user)->put($section, ['timeline_widget_mode' => 'none', 'led_password' => 'panel-secret']);
    expect(DisplaySettings::getLedPassword($this->display->fresh()))->toBe('panel-secret');

    $profile = DisplayProfile::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Qbic panels']);
    ProfileSettings::set($profile, 'led_password', 'profile-secret', 'string');
    $this->display->update(['display_profile_id' => $profile->id]);

    $this->actingAs($this->user)->put($section, ['timeline_widget_mode' => 'none', 'led_password' => '']);
    expect(DisplaySettings::getLedPassword($this->display->fresh()))->toBe('profile-secret');

    ProfileSettings::delete($profile, 'led_password');
    expect(DisplaySettings::getLedPassword($this->display->fresh()))->toBeNull();
});

test('display and profile LED passwords preserve spaces exactly', function (string $password) {
    $profile = DisplayProfile::factory()->create(['workspace_id' => $this->workspace->id]);
    $this->actingAs($this->user)->put(route('profiles.update', $profile), [
        'name' => 'Qbic panels',
        'led_password' => $password,
    ])->assertSessionHasNoErrors();
    expect(ProfileSettings::get($profile->fresh(), 'led_password'))->toBe($password);

    $this->actingAs($this->user)->put(route('displays.section.update', [
        'display' => $this->display,
        'section' => DisplaySettingSections::DISPLAY,
    ]), ['timeline_widget_mode' => 'none', 'led_password' => $password])->assertSessionHasNoErrors();
    expect(DisplaySettings::getLedPassword($this->display->fresh()))->toBe($password);
})->with(['  panel secret  ', '   ']);

test('only the tablet assigned to a display gets its LED password', function () {
    $other = Display::factory()->create([
        'workspace_id' => $this->workspace->id,
        'user_id' => $this->user->id,
        'status' => DisplayStatus::ACTIVE,
    ]);
    DisplaySettings::setLedPassword($this->display, 'panel-secret');
    DisplaySettings::setLedPassword($other, 'other-secret');

    $device = Device::factory()->create([
        'user_id' => $this->user->id,
        'workspace_id' => $this->workspace->id,
        'display_id' => $this->display->id,
    ]);

    $settings = collect($this->actingAs($device)->getJson('/api/displays')->assertOk()->json('data'))
        ->mapWithKeys(fn ($display) => [$display['id'] => $display['settings']]);

    expect($settings[$this->display->id]['led_password'])->toBe('panel-secret')
        ->and($settings[$other->id])->not->toHaveKey('led_password');
});
