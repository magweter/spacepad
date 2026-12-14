<?php

namespace App\Http\Controllers;

use App\Helpers\DisplaySettings;
use App\Helpers\DisplaySettingSections;
use App\Helpers\ProfileSettings;
use App\Http\Requests\DisplayProfileRequest;
use App\Models\Display;
use App\Models\DisplayProfile;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Analytics\Umami;
use App\Services\ImageService;
use App\Support\DisplaySettingsForm;
use App\Support\PortalShell;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ProfilesController extends Controller
{
    public function __construct(
        protected ImageService $imageService
    ) {}

    /**
     * The profiles page: every profile as a card, each opening its edit page.
     * A free workspace sees the page with an upgrade note instead of a hard error, the same way the
     * old dashboard tab showed a teaser.
     */
    public function index(Request $request): Response
    {
        $user = $request->user();
        $workspace = $user->getSelectedWorkspace();
        abort_unless($workspace !== null, 404);

        $hasPro = $user->hasProForCurrentWorkspace();

        $profiles = $hasPro
            ? DisplayProfile::where('workspace_id', $workspace->id)
                ->with(['user', 'settings', 'displays.settings'])
                ->orderBy('name')
                ->get()
            : collect();

        return Inertia::render('Profiles/Index', [
            'shell' => PortalShell::for($request, $workspace, 'profiles'),
            'hasPro' => $hasPro,
            'profiles' => $profiles->map(fn (DisplayProfile $profile) => $this->listItem($user, $profile))->values()->all(),
            'urls' => [
                'create' => route('profiles.create'),
                'displays' => route('displays.index'),
                'upgrade' => route('billing.index'),
            ],
        ]);
    }

    /**
     * Show the form for creating a new profile.
     */
    public function create(Request $request): Response
    {
        $user = $request->user();

        if (! $user->hasProForCurrentWorkspace()) {
            abort(403, 'Profiles is a Pro feature. Please upgrade to access this feature.');
        }

        $this->authorize('create', DisplayProfile::class);

        $workspace = $user->getSelectedWorkspace();

        if (! $workspace) {
            abort(404, 'No workspace found');
        }

        return $this->form($request, $workspace, null);
    }

    /**
     * Store a newly created profile.
     */
    public function store(DisplayProfileRequest $request): RedirectResponse
    {
        $user = auth()->user();

        if (! $user->hasProForCurrentWorkspace()) {
            abort(403, 'Profiles is a Pro feature. Please upgrade to access this feature.');
        }

        $this->authorize('create', DisplayProfile::class);

        $workspace = $user->getSelectedWorkspace();

        if (! $workspace) {
            abort(404, 'No workspace found');
        }

        $profile = DisplayProfile::create([
            'workspace_id' => $workspace->id,
            'user_id' => $user->id,
            'name' => $request->validated('name'),
        ]);

        $this->applySettings($profile, $request);

        Umami::event('profile_created', [], $workspace, $user);

        return redirect()->route('profiles.edit', $profile)
            ->with('success', 'Profile created.');
    }

    /**
     * Turn a display's settings into a new profile, and let the display follow it.
     *
     * The profile gets the display's resolved values (its own, else its current profile's, else the
     * defaults), so the tablet looks and behaves exactly as before. Its images are copied, so the
     * profile owns its files. The display's own values for those keys are then dropped: they equal the
     * profile's now, and keeping them would mark every section as "own settings".
     */
    public function fromDisplay(Request $request, Display $display): RedirectResponse
    {
        $user = $request->user();
        $this->authorize('update', $display);
        $this->authorize('create', DisplayProfile::class);

        $workspace = $display->workspace;
        abort_unless($workspace && $user->hasProForWorkspace($workspace), 403, 'Profiles is a Pro feature. Please upgrade to access this feature.');

        $data = $request->validate(['name' => ['required', 'string', 'max:255']], [
            'name.required' => 'Give the profile a name.',
        ]);

        $display->load('settings', 'profile.settings');

        $profile = DisplayProfile::create([
            'workspace_id' => $workspace->id,
            'user_id' => $user->id,
            'name' => $data['name'],
        ]);

        $types = DisplaySettingSections::allProfileKeys();
        $advertisement = $user->hasAdvertisementFeature($workspace);

        foreach (DisplaySettingsForm::displayValues($display) as $key => $value) {
            if (! isset($types[$key]) || ($value === '' || $value === null)) {
                continue;
            }
            if (str_starts_with($key, 'advertisement_') && ! $advertisement) {
                continue;
            }
            ProfileSettings::set($profile, $key, $value, $types[$key]);
        }

        // An image the profile could not take over stays the display's own, so nothing disappears.
        $keep = [];
        $images = ['logo' => 'logo', 'background_image' => 'background', 'advertisement_image' => 'advertisement'];
        foreach ($images as $key => $type) {
            $path = DisplaySettings::getSetting($display, $key);
            $copy = $path && ($key !== 'advertisement_image' || $advertisement)
                ? $this->imageService->copyImageToProfile($path, $profile, $type) : null;

            if ($copy) {
                // The display's own file is left in place: after a profile was deleted, several
                // displays can hold the same path, and removing it here would strip it from them.
                ProfileSettings::set($profile, $key, $copy, 'string');
            } elseif (($own = DisplaySettings::getOwnSetting($display, $key)) !== null) {
                $keep[$key] = $own;
            }
        }

        foreach (array_keys(DisplaySettingSections::all()) as $section) {
            DisplaySettings::resetSection($display, $section);
        }
        foreach ($keep as $key => $path) {
            DisplaySettings::setSetting($display, $key, $path, 'string');
        }

        $display->update(['display_profile_id' => $profile->id]);
        $display->touch();

        return back()->with('success', "Profile {$profile->name} created. This display follows it now; link more displays to it from the Displays page.");
    }

    /**
     * Show the form for editing the specified profile.
     */
    public function edit(Request $request, DisplayProfile $profile): Response
    {
        $user = $request->user();

        if (! $user->hasProForCurrentWorkspace()) {
            abort(403, 'Profiles is a Pro feature. Please upgrade to access this feature.');
        }

        $this->authorize('update', $profile);

        return $this->form($request, $profile->workspace, $profile);
    }

    /**
     * Update the specified profile.
     */
    public function update(DisplayProfileRequest $request, DisplayProfile $profile): RedirectResponse
    {
        $user = auth()->user();

        if (! $user->hasProForCurrentWorkspace()) {
            abort(403, 'Profiles is a Pro feature. Please upgrade to access this feature.');
        }

        $this->authorize('update', $profile);

        $profile->update(['name' => $request->validated('name')]);

        $this->applySettings($profile, $request);

        return redirect()->route('profiles.edit', $profile)
            ->with('success', 'Profile saved. Displays that follow it pick up the changes within a minute.');
    }

    /**
     * Remove the specified profile.
     *
     * The profile's values are copied onto the linked displays first, so rooms keep behaving exactly
     * as they did. Without that copy the displays would fall back to the built-in defaults the moment
     * the foreign key is nulled — a silent change on every wall.
     */
    public function destroy(DisplayProfile $profile): RedirectResponse
    {
        $user = auth()->user();

        if (! $user->hasProForCurrentWorkspace()) {
            abort(403, 'Profiles is a Pro feature. Please upgrade to access this feature.');
        }

        $this->authorize('delete', $profile);

        $this->copySettingsToLinkedDisplays($profile);

        $profile->delete();

        return redirect()->route('profiles.index')
            ->with('success', 'Profile deleted. Linked displays kept its settings as their own.');
    }

    /**
     * The profile editor, shared by create and edit.
     */
    private function form(Request $request, Workspace $workspace, ?DisplayProfile $profile): Response
    {
        $user = $request->user();
        $advertisement = $user->hasAdvertisementFeature($workspace);
        $linked = $profile ? $profile->displays()->with('settings')->orderBy('name')->get() : collect();

        return Inertia::render('Profiles/Edit', [
            'shell' => PortalShell::for($request, $workspace, 'profiles'),
            'profile' => $profile ? [
                'id' => $profile->id,
                'name' => $profile->name,
                'canDelete' => $user->can('delete', $profile),
                'deleteUrl' => route('profiles.destroy', $profile),
            ] : null,
            'displays' => $linked->map(fn (Display $display) => $this->linkedDisplay($display))->values()->all(),
            'sections' => collect(DisplaySettingsForm::sections())
                ->reject(fn ($s, $key) => $key === DisplaySettingSections::ADVERTISEMENT && ! $advertisement)
                ->all(),
            'values' => DisplaySettingsForm::profileValues($profile),
            'images' => DisplaySettingsForm::profileImages($profile),
            'options' => DisplaySettingsForm::options(),
            'urls' => [
                'back' => route('profiles.index'),
                'save' => $profile ? route('profiles.update', $profile) : route('profiles.store'),
                'displays' => route('displays.index'),
            ],
        ]);
    }

    /**
     * A profile on the overview: what it is used for and what it turns on, enough to pick one.
     *
     * @return array<string, mixed>
     */
    private function listItem(User $user, DisplayProfile $profile): array
    {
        $values = DisplaySettingsForm::profileValues($profile);

        return [
            'id' => $profile->id,
            'name' => $profile->name,
            'displays' => $profile->displays->count(),
            'customised' => $profile->displays->filter(fn ($d) => DisplaySettings::deviatesFromProfile($d))->count(),
            'createdBy' => $profile->user?->name,
            'updated' => $profile->updated_at?->diffForHumans(),
            'booking' => (bool) ($values['booking_enabled'] ?? false),
            'checkIn' => (bool) ($values['check_in_enabled'] ?? false),
            'font' => $values['font_family'] ?? null,
            'canUpdate' => $user->can('update', $profile),
            'editUrl' => route('profiles.edit', $profile),
        ];
    }

    /**
     * A display that follows a profile, with the sections it holds its own values for.
     *
     * @return array<string, mixed>
     */
    private function linkedDisplay(Display $display): array
    {
        $own = collect(DisplaySettingSections::all())
            ->filter(fn ($s, $key) => ! DisplaySettings::sectionFollowsProfile($display, $key))
            ->map(fn ($s) => $s['label'])
            ->values()->all();

        return [
            'id' => $display->id,
            'name' => $display->name ?: $display->display_name,
            'roomName' => $display->display_name,
            'status' => $display->status?->value,
            'statusLabel' => $display->status?->label(),
            'ownSections' => $own,
            'url' => route('displays.configure', $display),
        ];
    }

    /**
     * Handle the profile's uploaded images: logo, background (upload or bundled default) and the
     * advertisement image. Displays that follow this profile resolve to these paths automatically.
     */
    private function applyImages(DisplayProfile $profile, DisplayProfileRequest $request): void
    {
        // Logo
        if ($request->boolean('remove_logo')) {
            $this->imageService->removeProfileImageFile($profile, 'logo');
            ProfileSettings::delete($profile, 'logo');
        } elseif ($request->hasFile('logo')) {
            $path = $this->imageService->storeProfileImageFile($request->file('logo'), $profile, 'logo');
            if ($path) {
                $this->imageService->removeProfileImageFile($profile, 'logo');
                ProfileSettings::set($profile, 'logo', $path, 'string');
            }
        }

        // Background: removal, custom upload or one of the bundled defaults
        if ($request->boolean('remove_background_image')) {
            $this->imageService->removeProfileImageFile($profile, 'background_image');
            ProfileSettings::delete($profile, 'background_image');
        } elseif ($request->hasFile('background_image')) {
            $path = $this->imageService->storeProfileImageFile($request->file('background_image'), $profile, 'background');
            if ($path) {
                $this->imageService->removeProfileImageFile($profile, 'background_image');
                ProfileSettings::set($profile, 'background_image', $path, 'string');
            }
        } elseif ($request->filled('default_background')) {
            $key = $request->input('default_background');
            if (isset(ImageService::DEFAULT_BACKGROUNDS[$key])) {
                $this->imageService->removeProfileImageFile($profile, 'background_image');
                ProfileSettings::set($profile, 'background_image', $key, 'string');
            }
        }

        // Advertisement image
        if ($request->boolean('remove_advertisement_image')) {
            $this->imageService->removeProfileImageFile($profile, 'advertisement_image');
            ProfileSettings::delete($profile, 'advertisement_image');
        } elseif ($request->hasFile('advertisement_image')) {
            if (! auth()->user()->hasAdvertisementFeature($profile->workspace)) {
                abort(403, 'Advertisement feature is not enabled for your account.');
            }
            $path = $this->imageService->storeProfileImageFile($request->file('advertisement_image'), $profile, 'advertisement');
            if ($path) {
                $this->imageService->removeProfileImageFile($profile, 'advertisement_image');
                ProfileSettings::set($profile, 'advertisement_image', $path, 'string');
            }
        }
    }

    /**
     * Serve a profile image for the previews on the profile form.
     */
    public function serveImage(DisplayProfile $profile, string $type)
    {
        $this->authorize('update', $profile);

        return $this->imageService->serveProfileImage($profile, $type);
    }

    /**
     * Write the profile's settings onto each linked display, leaving values the display already
     * overrides untouched.
     */
    private function copySettingsToLinkedDisplays(DisplayProfile $profile): void
    {
        $profileSettings = ProfileSettings::all($profile);

        if ($profileSettings === []) {
            return;
        }

        $types = DisplaySettingSections::allProfileKeys();

        foreach ($profile->displays()->with('settings')->get() as $display) {
            $ownKeys = $display->settings->pluck('key')->all();

            foreach ($profileSettings as $key => $value) {
                // An existing override is the display's own choice; never overwrite it.
                if (in_array($key, $ownKeys, true)) {
                    continue;
                }

                DisplaySettings::setSetting($display, $key, $value, $types[$key] ?? 'string');
            }
        }
    }

    /**
     * Persist the profile's settings from the validated request.
     */
    private function applySettings(DisplayProfile $profile, DisplayProfileRequest $request): void
    {
        // Booleans — always stored so the profile can override non-default values.
        $booleans = [
            'check_in_enabled', 'booking_enabled', 'hide_admin_actions', 'view_schedule',
            'allow_future_bookings', 'extend_enabled', 'show_organizer',
            'show_meeting_title', 'show_meeting_location', 'all_day_events_block', 'led_enabled',
            'advertisement_enabled',
        ];
        foreach ($booleans as $key) {
            ProfileSettings::set($profile, $key, $request->boolean($key), 'boolean');
        }

        // Enumerated / string selects
        ProfileSettings::set($profile, 'timeline_widget_mode', $request->input('timeline_widget_mode', 'none'), 'string');
        ProfileSettings::set($profile, 'cancel_permission', $request->input('cancel_permission', 'all'), 'string');
        ProfileSettings::set($profile, 'border_thickness', $request->input('border_thickness', 'medium'), 'string');
        ProfileSettings::set($profile, 'theme', $request->input('theme') ?: 'classic', 'string');
        ProfileSettings::set($profile, 'font_family', $request->input('font_family', 'Inter'), 'string');
        foreach (array_keys(DisplaySettings::FONT_SIZE_ELEMENTS) as $element) {
            ProfileSettings::set($profile, "font_size_{$element}", $request->input("font_size_{$element}") ?: 'normal', 'string');
        }

        // Integers
        ProfileSettings::set($profile, 'check_in_minutes', (int) $request->input('check_in_minutes', 15), 'integer');
        ProfileSettings::set($profile, 'check_in_grace_period', (int) $request->input('check_in_grace_period', 5), 'integer');

        // Text overrides and the LED password — empty clears the key so displays fall back to their default.
        foreach (['text_available', 'text_transitioning', 'text_reserved', 'text_checkin', 'led_password'] as $key) {
            $value = $request->input($key);
            if ($value !== null && $value !== '') {
                ProfileSettings::set($profile, $key, $value, 'string');
            } else {
                ProfileSettings::delete($profile, $key);
            }
        }

        $this->applyImages($profile, $request);

        // Advertisement timing is gated behind the advertisement feature (mirrors display settings).
        if (auth()->user()->hasAdvertisementFeature($profile->workspace)) {
            if ($request->filled('advertisement_interval')) {
                ProfileSettings::set($profile, 'advertisement_interval', (int) $request->input('advertisement_interval'), 'integer');
            }
            if ($request->filled('advertisement_duration')) {
                ProfileSettings::set($profile, 'advertisement_duration', (int) $request->input('advertisement_duration'), 'integer');
            }
        }
    }
}
