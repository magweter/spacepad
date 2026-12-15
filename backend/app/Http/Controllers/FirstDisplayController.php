<?php

namespace App\Http\Controllers;

use App\Enums\AccountStatus;
use App\Enums\FunnelStep;
use App\Enums\PermissionType;
use App\Exceptions\CalendarReauthRequired;
use App\Models\CalDAVAccount;
use App\Models\Device;
use App\Models\Display;
use App\Models\GoogleAccount;
use App\Models\OutlookAccount;
use App\Models\Room;
use App\Models\Workspace;
use App\Notifications\ItAdminCalendarRequest;
use App\Services\CalDAVService;
use App\Services\Funnel;
use App\Services\GoogleService;
use App\Services\OutlookService;
use App\Services\RoomDetailsService;
use App\Support\PortalShell;
use Google\Service\Exception as GoogleServiceException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Setting up a display: calendar, room, tablet, done. Four steps that can be left at any point.
 *
 * Reached from the end of onboarding and from the portal. The calendar connection runs through
 * the existing OAuth and CalDAV flows (they return here, see App\Support\OnboardingReturn) and
 * the display is created by DisplayController::store, so this controller only shows the steps.
 */
class FirstDisplayController extends Controller
{
    // Three steps: pairing ends the setup itself, with what to do next under the connect code.
    public const STEPS = ['calendar', 'room', 'tablet'];

    public function index(Request $request): Response
    {
        $user = $request->user();
        $workspace = $this->currentWorkspace($request);
        $accounts = $this->accounts($workspace);
        $display = $this->display($request, $workspace);
        $device = $display ? $this->device($workspace, $display) : null;

        // The first display walks through the calendar first. Adding another display starts at the
        // room: its calendar is picked (or connected) right there.
        $first = ! $workspace->displays()->when($display, fn ($q) => $q->whereKeyNot($display->id))->exists();
        $steps = $first ? self::STEPS : ['room', 'tablet'];

        // An old link to the former "done" step lands on pairing, which now shows the next steps.
        $requested = $request->query('step') === 'done' ? 'tablet' : $request->query('step');
        $step = in_array($requested, $steps, true)
            ? $requested
            : ($first && $accounts === [] ? 'calendar' : ($display === null ? 'room' : 'tablet'));

        return Inertia::render('FirstDisplay/Flow', [
            'step' => $step,
            'steps' => $steps,
            'first' => $first,
            // The account just connected from the setup, picked in the room step.
            'selectedAccount' => $request->query('account'),
            'shell' => PortalShell::for($request, $workspace, 'displays'),
            'accounts' => $accounts,
            'display' => $display ? ['id' => $display->id, 'name' => $display->display_name ?: $display->name] : null,
            'device' => $device ? ['name' => $device->name] : null,
            'signedInDevice' => $display && ! $device ? $this->signedInDevice($workspace, $display)?->name : null,
            'connectCode' => $display ? $workspace->getConnectCode($user) : null,
            'canCreateDisplay' => ! $user->shouldUpgradeForCurrentWorkspace(),
            'urls' => [
                'step' => route('setup.first-display'),
                'events' => route('onboarding.events'),
                'resources' => route('setup.first-display.resources'),
                'roomLookup' => route('setup.first-display.room-lookup'),
                'itRequest' => route('setup.first-display.it-request'),
                'deviceStatus' => route('setup.first-display.device-status', $display ? ['display' => $display->id] : []),
                'outlookAuth' => route('outlook-accounts.auth'),
                'googleAuth' => route('google-accounts.auth'),
                'caldavCreate' => route('caldav-accounts.create', ['onboarding' => 1]),
                'caldavStore' => route('caldav-accounts.store'),
                'displays' => route('displays.index'),
                'calendars' => route('calendars.index'),
                'displaysStore' => route('displays.store'),
                'live' => route('setup.first-display.live', $display ? ['display' => $display->id] : []),
                'configure' => $display ? route('displays.configure', $display) : null,
                'dashboard' => route('dashboard'),
            ],
        ]);
    }

    /**
     * Rooms of a Google account. A personal Gmail account, or a Workspace user without
     * directory access, gets a 403 or 404 from the Directory API: that account simply has
     * no rooms, and its calendars must still load.
     */
    private function fetchGoogleRooms(GoogleAccount $account): array
    {
        try {
            return app(GoogleService::class)->fetchRooms($account);
        } catch (GoogleServiceException $e) {
            if (! in_array($e->getCode(), [403, 404], true)) {
                throw $e;
            }

            logger()->info('Google account cannot list rooms, showing calendars only', [
                'account_id' => $account->id,
                'status' => $e->getCode(),
            ]);

            return [];
        }
    }

    /**
     * Rooms and calendars of a connected account, for picking the room.
     */
    public function resources(Request $request): JsonResponse
    {
        $data = $request->validate([
            'provider' => ['required', Rule::in(['outlook', 'google', 'caldav'])],
            'account' => ['required', 'string'],
        ]);

        $account = match ($data['provider']) {
            'outlook' => OutlookAccount::findOrFail($data['account']),
            'google' => GoogleAccount::findOrFail($data['account']),
            'caldav' => CalDAVAccount::findOrFail($data['account']),
        };
        $this->authorize('view', $account);

        $rooms = [];
        $calendars = [];

        try {
            if ($data['provider'] === 'outlook') {
                $roomList = app(OutlookService::class)->fetchRooms($account);
                $fetched = $roomList ?? [];
                // Kept, so the display created from this list gets the room's floor and seats.
                app(RoomDetailsService::class)->remember($account, $fetched);
                $rooms = collect($fetched)
                    ->map(fn ($room) => ['id' => $room['emailAddress'], 'name' => $room['displayName'], 'detail' => $room['emailAddress']])->values()->all();
                $fetchedCalendars = app(OutlookService::class)->fetchCalendars($account);
                // Null is a refused request: most often a personal account that signed in before it
                // got the calendar scopes. Signing in again fixes that, so say so rather than "nothing found".
                if ($fetchedCalendars === null && $rooms === []) {
                    return response()->json([
                        'rooms' => [],
                        'calendars' => [],
                        'error' => 'We could not load your rooms and calendars. Try again, or reconnect the account.',
                    ]);
                }
                // Only next to a list Microsoft gave: with none, every room would look added by email.
                if ($roomList !== null) {
                    $rooms = [...$rooms, ...$this->roomsAddedByEmail($account, $rooms)];
                }
                $calendars = collect($fetchedCalendars)
                    ->map(fn ($calendar) => ['id' => $calendar['id'], 'name' => $calendar['name'], 'detail' => null])->values()->all();
            } elseif ($data['provider'] === 'google') {
                $fetched = $this->fetchGoogleRooms($account);
                app(RoomDetailsService::class)->remember($account, $fetched);
                $rooms = collect($fetched)
                    ->map(fn ($room) => ['id' => $room->getResourceEmail(), 'name' => $room->getResourceName(), 'detail' => $room->getResourceEmail()])->values()->all();
                $calendars = collect(app(GoogleService::class)->fetchCalendars($account))
                    ->map(fn ($calendar) => ['id' => $calendar->getId(), 'name' => $calendar->getSummary(), 'detail' => null])->values()->all();
            } else {
                $calendars = collect(app(CalDAVService::class)->fetchCalendars($account))
                    ->map(fn ($calendar) => ['id' => $calendar['id'], 'name' => $calendar['name'], 'detail' => null])->values()->all();
            }
        } catch (CalendarReauthRequired $e) {
            // Signing in again fixes it, and the step offers that right under the message.
            return response()->json(['rooms' => [], 'calendars' => [], 'error' => $e->getMessage()]);
        } catch (Throwable $e) {
            report($e);

            if ($rooms === [] && $calendars === []) {
                return response()->json([
                    'rooms' => [],
                    'calendars' => [],
                    'error' => 'We could not load your rooms and calendars. Try again, or reconnect the account.',
                ]);
            }
        }

        return response()->json(['rooms' => $rooms, 'calendars' => $calendars, 'error' => null]);
    }

    /**
     * Rooms of this account already in use that Microsoft's room list leaves out: most often
     * ones hidden from the address book, added by their email address. Listed with the others,
     * so a second display on such a room does not need another lookup.
     */
    private function roomsAddedByEmail(OutlookAccount $account, array $listed): array
    {
        $known = collect($listed)->map(fn ($room) => strtolower($room['id']))->flip();

        return Room::query()
            ->whereHas('calendar', fn ($query) => $query->where('outlook_account_id', $account->id))
            ->orderBy('name')
            ->get(['email_address', 'name'])
            ->reject(fn (Room $room) => $known->has(strtolower($room->email_address)))
            ->unique(fn (Room $room) => strtolower($room->email_address))
            ->map(fn (Room $room) => ['id' => $room->email_address, 'name' => $room->name, 'detail' => $room->email_address, 'added' => true])
            ->values()
            ->all();
    }

    /**
     * A Microsoft 365 room looked up by its email address, for a room missing from the list
     * (most often one hidden from the address book, which Microsoft leaves out of Places).
     */
    public function lookupRoom(Request $request): JsonResponse
    {
        $data = $request->validate([
            'account' => ['required', 'string'],
            'email' => ['required', 'email', 'max:254'],
        ]);

        $account = OutlookAccount::findOrFail($data['account']);
        $this->authorize('view', $account);
        $email = strtolower(trim($data['email']));

        try {
            $room = app(OutlookService::class)->findRoomByEmail($account, $email);
        } catch (CalendarReauthRequired $e) {
            return response()->json(['room' => null, 'error' => $e->getMessage()]);
        } catch (Throwable $e) {
            $status = (int) $e->getCode();
            if (! in_array($status, [400, 401, 403, 404], true)) {
                report($e);
            }

            return response()->json(['room' => null, 'error' => match (true) {
                in_array($status, [400, 404], true) => "We could not find {$email} in Microsoft 365. Check the address.",
                in_array($status, [401, 403], true) => "{$email} exists, but Spacepad cannot read its calendar. Ask your Microsoft 365 admin to give ".($account->email ?: 'this account').' access to it.',
                default => 'We could not look up this room. Try again.',
            }]);
        }

        return response()->json(['room' => $room, 'error' => null]);
    }

    /**
     * Whether a tablet has paired for this display, polled by the tablet step.
     */
    public function deviceStatus(Request $request): JsonResponse
    {
        $workspace = $this->currentWorkspace($request);
        $display = $this->display($request, $workspace);
        $device = $display ? $this->device($workspace, $display) : null;
        $signedIn = $display && ! $device ? $this->signedInDevice($workspace, $display) : null;

        return response()->json(['paired' => $device !== null, 'name' => $device?->name, 'signedIn' => $signedIn?->name]);
    }

    /**
     * Mail an IT admin a request to connect the calendars, for someone without the rights.
     */
    public function itRequest(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255']], [
            'email.required' => 'Enter the email address of your IT admin.',
        ]);

        $user = $request->user();
        $workspace = $this->currentWorkspace($request);

        $key = 'it-request:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return back()->with('error', 'You sent a few requests already. Try again in an hour.');
        }
        RateLimiter::hit($key, 3600);

        Notification::route('mail', $data['email'])->notify(new ItAdminCalendarRequest(
            requesterName: $user->name,
            requesterEmail: $user->email,
            workspaceName: $workspace->name,
            microsoftConsentUrl: config('services.microsoft.enabled') ? app(OutlookService::class)->getAdminConsentUrl() : null,
            setupUrl: route('setup.first-display'),
        ));

        Funnel::record(FunnelStep::IT_REQUEST_SENT, $workspace, $user);

        return back()->with('success', "We emailed {$data['email']}. The rooms show up here once they have connected the calendar.");
    }

    /**
     * The display on the wall, inside the portal: the display and its tablet, and the way back.
     */
    public function live(Request $request): Response
    {
        $workspace = $this->currentWorkspace($request);
        $display = $this->display($request, $workspace);
        $device = $display ? $this->device($workspace, $display) : null;
        $account = $this->accounts($workspace)[0] ?? null;

        return Inertia::render('FirstDisplay/Live', [
            'shell' => PortalShell::for($request, $workspace, 'displays'),
            'display' => $display ? ['name' => $display->display_name ?: $display->name] : null,
            'device' => $device ? [
                'name' => $device->name,
                'online' => $device->last_activity_at?->gt(now()->subMinutes(10)) ?? false,
            ] : null,
            'provider' => $account['providerLabel'] ?? null,
            'urls' => ['dashboard' => route('dashboard')],
        ]);
    }

    /**
     * The display this flow is about: the one just created (passed along in the URL), else the
     * workspace's first. "Add another display" starts without one.
     */
    private function display(Request $request, Workspace $workspace): ?Display
    {
        if ($request->boolean('new')) {
            return null;
        }

        if ($id = $request->query('display')) {
            return $workspace->displays()->whereKey($id)->first();
        }

        return $workspace->displays()->oldest()->first();
    }

    /**
     * A tablet showing this display, or one paired in this workspace since it was created.
     */
    private function device(Workspace $workspace, Display $display): ?Device
    {
        // Only a tablet that shows this display: one that is merely signed in has not picked it.
        return Device::query()
            ->where('workspace_id', $workspace->id)
            ->where('display_id', $display->id)
            ->latest()
            ->first();
    }

    /**
     * A tablet that entered the code since the display was made but has not picked a display on
     * the tablet yet. The setup says so ("pick it on the tablet") instead of calling it connected.
     */
    private function signedInDevice(Workspace $workspace, Display $display): ?Device
    {
        return Device::query()
            ->where('workspace_id', $workspace->id)
            ->whereNull('display_id')
            ->where('created_at', '>=', $display->created_at)
            ->latest()
            ->first();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function accounts(Workspace $workspace): array
    {
        return self::accountsFor($workspace);
    }

    /**
     * The calendar accounts connected in a workspace, newest first per provider. Also used by the
     * Edit window of a display to switch its calendar.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function accountsFor(Workspace $workspace): array
    {
        $map = fn ($provider, $label) => fn ($account) => [
            'id' => $account->id,
            'provider' => $provider,
            'providerLabel' => $label,
            'name' => $account->name,
            'email' => $account->email ?? $account->username ?? null,
            'readOnly' => ($account->permission_type ?? null) === PermissionType::READ,
            // Lost access: the room step offers to sign in again right there.
            'needsSignIn' => ($account->status ?? null) === AccountStatus::ERROR,
        ];

        return collect()
            ->merge(OutlookAccount::where('workspace_id', $workspace->id)->latest()->get()->map($map('outlook', 'Microsoft 365')))
            ->merge(GoogleAccount::where('workspace_id', $workspace->id)->latest()->get()->map($map('google', 'Google')))
            ->merge(CalDAVAccount::where('workspace_id', $workspace->id)->latest()->get()->map($map('caldav', 'CalDAV')))
            ->values()
            ->all();
    }

    private function currentWorkspace(Request $request): Workspace
    {
        $workspace = $request->user()->getSelectedWorkspace();
        abort_unless($workspace !== null, 404);

        return $workspace;
    }
}
