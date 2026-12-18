<?php

use App\Enums\DisplayStatus;
use App\Enums\UsageType;
use App\Helpers\DisplaySettings;
use App\Helpers\ProfileSettings;
use App\Models\Display;
use App\Models\DisplayProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->active()->unlimited()->create();
    $this->workspace = $this->user->primaryWorkspace();
    session()->put('selected_workspace_id', $this->workspace->id);
});

test('the profiles page lists the workspace profiles as cards that open their edit page', function () {
    $first = DisplayProfile::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'A rooms']);
    DisplayProfile::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'B rooms']);
    Display::factory()->create(['workspace_id' => $this->workspace->id, 'display_profile_id' => $first->id, 'name' => 'Boardroom']);
    ProfileSettings::set($first, 'booking_enabled', true, 'boolean');
    // Another workspace's profile never shows.
    DisplayProfile::factory()->create(['workspace_id' => User::factory()->active()->unlimited()->create()->primaryWorkspace()->id]);

    $this->actingAs($this->user)
        ->get(route('profiles.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Profiles/Index')
            ->where('hasPro', true)
            ->where('shell.nav.4.active', true)
            ->has('profiles', 2)
            ->where('profiles.0.name', 'A rooms')
            ->where('profiles.0.displays', 1)
            ->where('profiles.0.customised', 0)
            ->where('profiles.0.booking', true)
            ->where('profiles.1.booking', false)
            ->where('profiles.0.canUpdate', true)
            ->where('profiles.0.editUrl', route('profiles.edit', $first))
            ->missing('selected'));
});

test('non-pro users see the profiles page with an upgrade note but cannot create one', function () {
    // Business user without a license/subscription is non-Pro in both cloud and self-hosted modes.
    $free = User::factory()->active()->create([
        'usage_type' => UsageType::BUSINESS,
    ]);
    session()->put('selected_workspace_id', $free->primaryWorkspace()->id);
    DisplayProfile::factory()->create(['workspace_id' => $free->primaryWorkspace()->id]);

    $this->actingAs($free)
        ->get(route('profiles.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Profiles/Index')
            ->where('hasPro', false)
            ->has('profiles', 0));

    $this->actingAs($free)->get(route('profiles.create'))->assertForbidden();
    $this->actingAs($free)->post(route('profiles.store'), ['name' => 'Nope'])->assertForbidden();
});

test('the profile editor gets the profile values, images and linked displays', function () {
    $profile = DisplayProfile::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Ground floor']);
    ProfileSettings::set($profile, 'font_family', 'Lato');
    ProfileSettings::set($profile, 'background_image', 'default_3');
    $display = Display::factory()->create(['workspace_id' => $this->workspace->id, 'display_profile_id' => $profile->id]);
    DisplaySettings::setSetting($display, 'text_available', 'Eigen tekst');

    $this->actingAs($this->user)
        ->get(route('profiles.edit', $profile))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Profiles/Edit')
            ->where('profile.name', 'Ground floor')
            ->where('values.font_family', 'Lato')
            ->where('images.background.default', 'default_3')
            ->where('images.logo.url', null)
            ->where('displays.0.ownSections', ['State texts'])
            ->where('urls.save', route('profiles.update', $profile))
            ->has('options.backgrounds', 8));
});

test('the create page starts from the defaults', function () {
    $this->actingAs($this->user)
        ->get(route('profiles.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Profiles/Edit')
            ->where('profile', null)
            ->where('values.font_family', 'Inter')
            ->where('values.cancel_permission', 'all')
            ->where('urls.save', route('profiles.store')));
});

test('user can create a profile with settings', function () {
    $response = $this->actingAs($this->user)->post(route('profiles.store'), [
        'name' => 'Meeting rooms NL',
        'booking_enabled' => '1',
        'font_family' => 'Roboto',
        'text_available' => 'Vrij',
    ]);

    $profile = DisplayProfile::where('name', 'Meeting rooms NL')->first();
    $response->assertRedirect(route('profiles.edit', $profile));
    $this->assertDatabaseHas('display_profiles', [
        'name' => 'Meeting rooms NL',
        'workspace_id' => $this->workspace->id,
        'user_id' => $this->user->id,
    ]);

    $profile = DisplayProfile::where('name', 'Meeting rooms NL')->first();
    expect(ProfileSettings::get($profile, 'booking_enabled'))->toBeTrue()
        ->and(ProfileSettings::get($profile, 'font_family'))->toBe('Roboto')
        ->and(ProfileSettings::get($profile, 'text_available'))->toBe('Vrij');
});

test('the profile form no longer assigns displays', function () {
    $display = Display::factory()->create([
        'workspace_id' => $this->workspace->id,
        'status' => DisplayStatus::ACTIVE,
    ]);

    // Posting display_ids must be ignored: assigning happens from the displays overview, so a
    // profile can never silently take a display away from another profile.
    $this->actingAs($this->user)->post(route('profiles.store'), [
        'name' => 'Bulk profile',
        'display_ids' => [$display->id],
    ])->assertRedirect();

    expect($display->fresh()->display_profile_id)->toBeNull();
});

test('updating a profile changes its settings and leaves the links alone', function () {
    $profile = DisplayProfile::factory()->create(['workspace_id' => $this->workspace->id]);
    $linked = Display::factory()->create(['workspace_id' => $this->workspace->id, 'display_profile_id' => $profile->id]);

    $this->actingAs($this->user)->put(route('profiles.update', $profile), [
        'name' => 'Renamed',
        'booking_enabled' => '1',
    ])->assertRedirect(route('profiles.edit', $profile));

    expect($profile->fresh()->name)->toBe('Renamed')
        ->and(ProfileSettings::get($profile->fresh(), 'booking_enabled'))->toBeTrue()
        ->and($linked->fresh()->display_profile_id)->toBe($profile->id);
});

test('deleting a profile copies its settings onto the linked displays', function () {
    $profile = DisplayProfile::factory()->create(['workspace_id' => $this->workspace->id]);
    ProfileSettings::set($profile, 'text_available', 'Vrij');
    ProfileSettings::set($profile, 'booking_enabled', true, 'boolean');

    $display = Display::factory()->create(['workspace_id' => $this->workspace->id, 'display_profile_id' => $profile->id]);
    // A value the display already overrides must survive untouched.
    DisplaySettings::setSetting($display, 'text_available', 'Eigen tekst');

    $this->actingAs($this->user)
        ->delete(route('profiles.destroy', $profile))
        ->assertRedirect(route('profiles.index'));

    $this->assertDatabaseMissing('display_profiles', ['id' => $profile->id]);

    $fresh = $display->fresh()->load('settings');
    expect($fresh->display_profile_id)->toBeNull()
        // Inherited value was copied down, so the room keeps behaving the same...
        ->and(DisplaySettings::getSetting($fresh, 'booking_enabled'))->toBeTrue()
        // ...and the display's own override won.
        ->and(DisplaySettings::getSetting($fresh, 'text_available'))->toBe('Eigen tekst');
});

test('a user cannot manage a profile in another workspace', function () {
    $other = User::factory()->active()->unlimited()->create();
    $otherProfile = DisplayProfile::factory()->create(['workspace_id' => $other->primaryWorkspace()->id]);

    $this->actingAs($this->user)
        ->get(route('profiles.edit', $otherProfile))
        ->assertForbidden();
});

test('a display can be linked to a profile from the configuration screen', function () {
    $profile = DisplayProfile::factory()->create(['workspace_id' => $this->workspace->id]);
    $display = Display::factory()->create(['workspace_id' => $this->workspace->id, 'user_id' => $this->user->id]);

    $this->actingAs($this->user)
        ->put(route('displays.profile.update', $display), ['display_profile_id' => $profile->id])
        ->assertRedirect(route('displays.configure', $display));

    expect($display->fresh()->display_profile_id)->toBe($profile->id);
});

test('the configuration screen names the followed profile and offers to switch it', function () {
    $profile = DisplayProfile::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Ground floor']);
    $display = Display::factory()->create([
        'workspace_id' => $this->workspace->id,
        'user_id' => $this->user->id,
        'display_profile_id' => $profile->id,
    ]);

    $this->actingAs($this->user)
        ->get(route('displays.configure', $display))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Configure/Index')
            ->where('shell.nav.2.active', true)
            ->where('profile.name', 'Ground floor')
            ->where('profile.editUrl', route('profiles.edit', $profile))
            // Nothing deviates yet, so there is nothing to reset.
            ->where('profile.deviates', false)
            // The profile is where the settings come from, so it is picked here too (the Displays
            // page still does it in bulk).
            ->where('profile.id', $profile->id)
            ->where('profiles', [['id' => $profile->id, 'name' => 'Ground floor']]));
});

test('the reset action appears only once a section has its own values', function () {
    $profile = DisplayProfile::factory()->create(['workspace_id' => $this->workspace->id]);
    $display = Display::factory()->create([
        'workspace_id' => $this->workspace->id,
        'user_id' => $this->user->id,
        'display_profile_id' => $profile->id,
    ]);

    $this->actingAs($this->user)
        ->get(route('displays.configure', $display))
        ->assertInertia(fn (Assert $page) => $page->where('profile.deviates', false));

    DisplaySettings::setSetting($display, 'text_available', 'Override');

    $this->actingAs($this->user)
        ->get(route('displays.configure', $display))
        ->assertInertia(fn (Assert $page) => $page->where('profile.deviates', true)
            ->where('sections.texts.follows', false)
            ->where('values.text_available', 'Override'));
});

test('a display without a profile is offered the picker with no profile chosen', function () {
    $display = Display::factory()->create([
        'workspace_id' => $this->workspace->id,
        'user_id' => $this->user->id,
        'display_profile_id' => null,
    ]);

    $this->actingAs($this->user)
        ->get(route('displays.configure', $display))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Configure/Index')
            ->where('profile', null)
            ->where('profiles', []));
});

test('resetting a display to its profile removes its own settings', function () {
    $profile = DisplayProfile::factory()->create(['workspace_id' => $this->workspace->id]);
    ProfileSettings::set($profile, 'text_available', 'Vrij');
    $display = Display::factory()->create([
        'workspace_id' => $this->workspace->id,
        'user_id' => $this->user->id,
        'display_profile_id' => $profile->id,
    ]);
    DisplaySettings::setSetting($display, 'text_available', 'Override');

    expect(DisplaySettings::getSetting($display->fresh(), 'text_available'))->toBe('Override');

    $this->actingAs($this->user)
        ->post(route('displays.settings.reset-to-profile', $display))
        ->assertRedirect(route('displays.configure', $display));

    // Own setting gone → now inherits the profile value.
    expect(DisplaySettings::getSetting($display->fresh(), 'text_available'))->toBe('Vrij');
});

test('a display\'s settings can be saved as a new profile that the display then follows', function () {
    Storage::fake('public');
    Storage::disk('public')->put('logos/own.png', 'png');

    $old = DisplayProfile::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Old']);
    ProfileSettings::set($old, 'font_family', 'Roboto', 'string');
    $display = Display::factory()->create(['workspace_id' => $this->workspace->id, 'display_profile_id' => $old->id, 'name' => 'Boardroom']);
    DisplaySettings::setSetting($display, 'booking_enabled', true, 'boolean');
    DisplaySettings::setSetting($display, 'text_available', 'Vrij', 'string');
    DisplaySettings::setSetting($display, 'logo', 'logos/own.png', 'string');

    $this->actingAs($this->user)
        ->from(route('displays.configure', $display))
        ->post(route('displays.save-as-profile', $display), ['name' => 'Meeting rooms'])
        ->assertRedirect(route('displays.configure', $display))
        ->assertSessionHas('success');

    $profile = DisplayProfile::where('name', 'Meeting rooms')->firstOrFail();
    $display->refresh();

    // The new profile holds the display's own values and what it inherited from the old profile.
    expect($profile->workspace_id)->toBe($this->workspace->id)
        ->and((bool) ProfileSettings::get($profile, 'booking_enabled'))->toBeTrue()
        ->and(ProfileSettings::get($profile, 'text_available'))->toBe('Vrij')
        ->and(ProfileSettings::get($profile, 'font_family'))->toBe('Roboto')
        ->and($display->display_profile_id)->toBe($profile->id)
        // The display follows the profile in every section, and looks the same as before.
        ->and($display->settings()->count())->toBe(0)
        ->and((bool) DisplaySettings::isBookingEnabled($display))->toBeTrue()
        ->and(DisplaySettings::getAvailableText($display))->toBe('Vrij');

    // The logo is copied, so the profile owns its own file and the display's file stays.
    $logo = ProfileSettings::get($profile, 'logo');
    expect($logo)->toStartWith('profiles/logos/');
    Storage::disk('public')->assertExists([$logo, 'logos/own.png']);
});

test('saving a display as a profile needs a name, Pro and a display in reach', function () {
    $display = Display::factory()->create(['workspace_id' => $this->workspace->id]);

    $this->actingAs($this->user)
        ->post(route('displays.save-as-profile', $display), ['name' => ''])
        ->assertSessionHasErrors('name');

    $other = Display::factory()->create(['workspace_id' => User::factory()->active()->unlimited()->create()->primaryWorkspace()->id]);
    $this->actingAs($this->user)
        ->post(route('displays.save-as-profile', $other), ['name' => 'Mine'])
        ->assertForbidden();

    $free = User::factory()->active()->create(['usage_type' => UsageType::BUSINESS]);
    session()->put('selected_workspace_id', $free->primaryWorkspace()->id);
    $freeDisplay = Display::factory()->create(['workspace_id' => $free->primaryWorkspace()->id]);
    $this->actingAs($free)
        ->post(route('displays.save-as-profile', $freeDisplay), ['name' => 'Mine'])
        ->assertForbidden();

    expect(DisplayProfile::count())->toBe(0);
});
