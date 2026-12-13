<?php

namespace App\Http\Controllers;

use App\Enums\DisplayStatus;
use App\Enums\FunnelStep;
use App\Events\UserOnboarded;
use App\Http\Requests\CreateDisplayRequest;
use App\Models\CalDAVAccount;
use App\Models\Calendar;
use App\Models\Display;
use App\Models\GoogleAccount;
use App\Models\OutlookAccount;
use App\Models\Room;
use App\Services\CalDAVService;
use App\Services\FreePlanDisplayLimit;
use App\Services\Funnel;
use App\Services\FunnelTracking;
use App\Services\GoogleService;
use App\Services\OutlookService;
use App\Services\RoomDetailsService;
use App\Support\PortalEvents;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DisplayController extends Controller
{
    public function __construct(
        protected OutlookService $outlookService,
        protected GoogleService $googleService,
        protected CalDAVService $caldavService,
        protected FreePlanDisplayLimit $freePlan
    ) {}

    /**
     * @throws Exception
     */
    public function store(CreateDisplayRequest $request): RedirectResponse
    {
        $validatedData = $request->validated();

        $provider = $validatedData['provider'];
        $accountId = $validatedData['account'];

        // Check on access to create multiple displays (workspace-aware Pro check)
        if (auth()->user()->shouldUpgradeForCurrentWorkspace()) {
            return redirect()->back()->with('error', 'You require an active Pro license to create multiple displays.');
        }

        // Resolve the account and make sure the caller may use it. Existence alone is not
        // enough: the ULID of another tenant's account would otherwise let a user attach a
        // display to that tenant's calendar and read its events through the stored token.
        $account = match ($provider) {
            'outlook' => OutlookAccount::findOrFail($accountId),
            'google' => GoogleAccount::findOrFail($accountId),
            'caldav' => CalDAVAccount::findOrFail($accountId),
            default => throw new \InvalidArgumentException('Invalid provider')
        };
        $this->authorize('view', $account);

        $user = auth()->user();

        // Get workspace from request, session (selected workspace), or default to primary
        $workspaceId = $validatedData['workspace_id']
            ?? session()->get('selected_workspace_id')
            ?? $user->primaryWorkspace()?->id;

        if (! $workspaceId) {
            return redirect()->back()->with('error', 'No workspace found. Please contact support.');
        }

        // Verify user has access to this workspace
        $workspace = $user->workspaces()->find($workspaceId);
        if (! $workspace) {
            return redirect()->back()->with('error', 'You do not have access to this workspace.');
        }

        // Any member of the workspace may add displays to it; only workspace administration
        // (members, billing) is restricted to owners and admins.
        if (! $workspace->hasMember($user)) {
            return redirect()->back()->with('error', 'You do not have permission to create displays in this workspace.');
        }

        // The account must live in the workspace the display is created in, so a member of
        // two workspaces cannot pull one workspace's calendar into the other.
        if ($account->workspace_id !== null && $account->workspace_id !== $workspace->id) {
            abort(403, 'This calendar account does not belong to the selected workspace.');
        }

        $display = DB::transaction(function () use ($validatedData, $workspace) {
            // Handle room or calendar selection
            $calendar = $this->createCalendar($validatedData, $workspace);

            return Display::create([
                'user_id' => auth()->id(),
                'workspace_id' => $workspace->id,
                'name' => $validatedData['name'],
                'display_name' => $validatedData['displayName'],
                'status' => DisplayStatus::READY,
                'calendar_id' => $calendar->id,
            ]);
        });

        if ($display) {
            // The floor and seats the provider keeps for the room, from the list the room picker
            // just fetched. Never a fresh call here: creating a display must not wait on it.
            app(RoomDetailsService::class)->fillMissing($display, fetch: false);

            event(new UserOnboarded($request->user(), $display));
            FunnelTracking::displayCreated($workspace);
        }

        // Created from the display setup: carry on with pairing the tablet.
        if ($display && $request->boolean('from_onboarding')) {
            Funnel::record(FunnelStep::ONBOARDING_STEP_COMPLETED, $workspace, $request->user(), ['step' => 'room']);

            return redirect()->route('setup.first-display', ['step' => 'tablet', 'display' => $display->id]);
        }

        return redirect()->route('displays.index', $display ? ['display' => $display->id] : [])->with($display ? 'success' : 'error', $display ?
            'Display created! Now enter the connect code in the app on your tablet to connect it to the display.' :
            'Display could not be created. Please try again later.'
        );
    }

    /**
     * Rename a display: the dashboard-only device name, the room name on the tablet and the location
     * and seat count printed under it.
     *
     * Both were only settable while creating the display, so a room that was renamed, moved or
     * mistyped had to be deleted and set up again — including reconnecting the tablet.
     */
    public function update(Request $request, Display $display): RedirectResponse
    {
        $this->authorize('update', $display);

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'display_name' => 'required|string|max:255',
            'location' => 'nullable|string|max:64',
            'capacity' => 'nullable|integer|min:1|max:999',
        ]);

        // An emptied field clears the value instead of keeping the old one.
        $display->update([...$data, 'location' => $data['location'] ?? null, 'capacity' => $data['capacity'] ?? null]);

        // Bust the kiosk cache so the tablet picks up a new room name without waiting for its
        // next settings poll to happen to land after the write.
        $display->touch();

        // Back to where it was edited: the configure page, or the Edit window on the Displays page
        // or the overview (which a free workspace uses too; the configure page is Pro).
        return back()->with('success', 'Display information updated. Changes may take up to 1 minute to appear on your display.');
    }

    /**
     * What the Edit window needs to switch a display's calendar: the workspace's accounts, where
     * their rooms and calendars come from, and where to connect another account.
     */
    public function calendarOptions(Request $request, Display $display): JsonResponse
    {
        $this->authorize('update', $display);

        return response()->json([
            'accounts' => FirstDisplayController::accountsFor($display->workspace),
            'urls' => [
                'resources' => route('setup.first-display.resources'),
                'update' => route('displays.calendar.update', $display),
                'connect' => route('calendars.index'),
            ],
        ]);
    }

    /**
     * Point a display at another room or calendar, from the Edit window. Free like the rest of Edit.
     *
     * The account must belong to the display's workspace (the same check as creating a display).
     * The old calendar's webhook subscriptions go; the renewal job subscribes to the new one. The old
     * calendar is removed once no display uses it, as on delete.
     */
    public function updateCalendar(Request $request, Display $display): RedirectResponse
    {
        $this->authorize('update', $display);

        $data = $request->validate([
            'provider' => 'required|string|in:outlook,google,caldav',
            'account' => 'required|string',
            'room' => 'required_without:calendar|nullable|string',
            'calendar' => 'required_without:room|nullable|string',
        ], [
            'room.required_without' => 'Pick a room or a calendar.',
            'calendar.required_without' => 'Pick a room or a calendar.',
        ]);

        $account = match ($data['provider']) {
            'outlook' => OutlookAccount::findOrFail($data['account']),
            'google' => GoogleAccount::findOrFail($data['account']),
            'caldav' => CalDAVAccount::findOrFail($data['account']),
        };
        $this->authorize('view', $account);
        abort_if($account->workspace_id !== null && $account->workspace_id !== $display->workspace_id, 403,
            'This calendar account does not belong to the workspace of this display.');

        $data = array_filter($data, fn ($v) => $v !== null && $v !== '');
        $old = $display->calendar;

        DB::transaction(function () use ($display, $data) {
            $calendar = $this->createCalendar($data, $display->workspace);
            if ($calendar->id === $display->calendar_id) {
                return;
            }

            $display->eventSubscriptions()->delete();
            $display->update(['calendar_id' => $calendar->id, 'last_sync_at' => null]);
        });

        $display->refresh();
        if ($old && $old->id !== $display->calendar_id && $old->displays()->count() === 0) {
            $old->delete();
        }
        PortalEvents::forget($display);
        $display->touch();

        return back()->with('success', 'Calendar changed. The tablet shows the new room within a minute.');
    }

    public function updateStatus(Request $request, Display $display): RedirectResponse
    {
        $this->authorize('update', $display);

        $data = $request->validate([
            'status' => 'required|in:active,deactivated',
        ]);

        if ($data['status'] === DisplayStatus::ACTIVE->value && $this->freePlan->hasOtherLiveDisplay($display)) {
            return $this->backTo($request, $display)
                ->with('error', 'The free plan has one active display. Upgrade to Pro to use more.');
        }

        // Paused or resumed by hand: no longer the free plan's doing, so Pro does not bring it back.
        $display->update(['status' => $data['status'], 'paused_for_plan' => false]);

        return $this->backTo($request, $display)
            ->with('status', 'Display status has been changed.');
    }

    /**
     * On the free plan, pick which display is the active one. The current one waits for Pro.
     */
    public function makeActive(Request $request, Display $display): RedirectResponse
    {
        $this->authorize('update', $display);

        $this->freePlan->makeActive($display);

        return $this->backTo($request, $display)
            ->with('success', 'This display is now the active one.');
    }

    public function delete(Request $request, Display $display): RedirectResponse
    {
        $this->authorize('delete', $display);

        // Get the calendar associated with the display
        $calendar = $display->calendar;

        // Delete the display
        $display->eventSubscriptions()->delete();
        $display->delete();

        // Delete the calendar if it has no displays
        if ($calendar && $calendar->displays()->count() === 0) {
            $calendar->delete();
        }

        // Back where it was deleted, without the details window of a display that is gone.
        return $this->backTo($request, null)
            ->with('status', 'Display has successfully been deleted.');
    }

    /**
     * Back to the page the action came from (the overview, the Displays page), never somewhere
     * else. The Displays page keeps the open display in ?display=; after a delete that is dropped.
     * Without a usable referrer (a direct request), the Displays page.
     */
    private function backTo(Request $request, ?Display $display): RedirectResponse
    {
        $fallback = route('displays.index', $display ? ['display' => $display->id] : []);
        $previous = $request->headers->get('referer');

        if (! $previous || ! str_starts_with($previous, rtrim(config('app.url'), '/')) && parse_url($previous, PHP_URL_HOST) !== $request->getHost()) {
            return redirect()->to($fallback);
        }

        if ($display === null) {
            $parts = parse_url($previous);
            parse_str($parts['query'] ?? '', $query);
            unset($query['display']);
            $previous = strtok($previous, '?').($query ? '?'.http_build_query($query) : '');
        }

        return redirect()->to($previous);
    }

    private function createCalendar(array $validatedData, $workspace): Calendar
    {
        $provider = $validatedData['provider'];
        $accountId = $validatedData['account'];
        $userId = auth()->id();

        if (isset($validatedData['room'])) {
            $roomData = explode(',', $validatedData['room']);
            $calendarId = $roomData[0];
            $calendarName = $this->extractCalendarName($roomData[1] ?? '');

            $calendar = Calendar::firstOrCreate([
                'calendar_id' => $calendarId,
                'workspace_id' => $workspace->id,
            ], [
                'calendar_id' => $calendarId,
                'user_id' => $userId,
                'workspace_id' => $workspace->id,
                "{$provider}_account_id" => $accountId,
                'name' => $calendarName,
            ]);

            Room::firstOrCreate([
                'email_address' => $calendarId,
                'workspace_id' => $workspace->id,
            ], [
                'email_address' => $calendarId,
                'user_id' => $userId,
                'workspace_id' => $workspace->id,
                'calendar_id' => $calendar->id,
                'name' => $calendarName,
            ]);

            return $calendar;
        }

        $calendarData = explode(',', $validatedData['calendar']);
        $calendarName = $this->extractCalendarName($calendarData[1] ?? '');

        $calendar = Calendar::firstOrCreate([
            'calendar_id' => $calendarData[0],
            'workspace_id' => $workspace->id,
        ], [
            'user_id' => $userId,
            'workspace_id' => $workspace->id,
            "{$provider}_account_id" => $accountId,
            'calendar_id' => $calendarData[0],
            'name' => $calendarName,
        ]);

        return $calendar;
    }

    /**
     * Extract calendar name from a value that might be a URL or a plain name.
     * Truncates to 255 characters to fit the database column.
     */
    private function extractCalendarName(string $value): string
    {
        // If empty, return a default name
        if (empty($value)) {
            return 'Calendar';
        }

        // Truncate to 255 characters to fit the database column
        return mb_substr($value, 0, 255);
    }
}
