<?php

namespace App\Http\Controllers;

use App\Enums\AccountStatus;
use App\Enums\CancellationReason;
use App\Enums\GoogleBookingMethod;
use App\Enums\PermissionType;
use App\Models\CalDAVAccount;
use App\Models\Device;
use App\Models\Display;
use App\Models\DisplayProfile;
use App\Models\GoogleAccount;
use App\Models\OutlookAccount;
use App\Models\Workspace;
use App\Services\FunnelTracking;
use App\Support\DisplaySettingsForm;
use App\Support\PortalEvents;
use App\Support\PortalRooms;
use App\Support\PortalShell;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The portal's landing page: what blocks the product, the rooms right now, a few key figures and
 * what is left to set up.
 *
 * Room status comes from the events the displays already have in the cache (filled when a tablet
 * asks for them), so opening the overview never calls a calendar provider. A display whose tablet
 * has not asked yet shows as "no data yet". With caching off (local development) the events are
 * fetched on the spot instead, within the limits of App\Support\PortalEvents.
 */
class OverviewController extends Controller
{
    /** Flashes that open a modal on the calendars page. */
    private const CLASSIC_FLASHES = [
        'open-service-account-modal',
        'open-google-booking-method-modal',
        'open-microsoft-booking-method-modal',
        'needs_admin_consent',
    ];

    public function __invoke(Request $request): Response|RedirectResponse
    {
        // Old links to a tab, and flows that end in a modal, still belong to the classic page.
        if ($request->filled('tab') || collect(self::CLASSIC_FLASHES)->contains(fn ($key) => $request->session()->has($key))) {
            $request->session()->reflash();

            // Old tab links go to their own page now; the modal flows end on the calendars page.
            return match ($request->query('tab')) {
                'boards' => redirect()->route('boards.index'),
                'profiles' => redirect()->route('profiles.index'),
                'displays' => redirect()->route('displays.index'),
                default => redirect()->route('calendars.index'),
            };
        }

        $user = $request->user();
        $workspace = $user->getSelectedWorkspace();
        abort_unless($workspace !== null, 404);

        PortalEvents::reset();
        $displays = Display::where('workspace_id', $workspace->id)->with(['calendar', 'profile'])->orderBy('name')->get();
        $devices = Device::where('workspace_id', $workspace->id)->get();
        $accounts = $this->accounts($workspace);
        $hasPro = $workspace->hasPro();

        if ($devices->isNotEmpty()) {
            FunnelTracking::devicePaired($workspace);
        }

        $cancellation = $user->can('manageBilling', $workspace) ? $workspace->pendingCancellationFeedback() : null;

        return Inertia::render('Overview/Index', [
            'shell' => PortalShell::for($request, $workspace, 'overview'),
            // Rooms first: reading them records which calendars failed, which the notices report.
            'rooms' => $displays->map(fn (Display $display) => PortalRooms::room($display, $devices))->values()->all(),
            'notices' => $this->notices($request, $workspace, $displays),
            'checklist' => [
                'calendar' => $accounts !== [],
                'display' => $displays->isNotEmpty(),
                'tablet' => $devices->isNotEmpty(),
                'teammate' => $workspace->members()->count() > 1 || $workspace->invitations()->exists(),
                'board' => $workspace->boards()->exists(),
            ],
            // Steps ticked off by hand; the list counts them as done and can untick them.
            'skippedSteps' => array_values($workspace->skipped_setup_steps ?? []),
            'hasPro' => $hasPro,
            // The Boards and Profiles cards: a few of each, Pro only.
            'boards' => $hasPro ? $this->boards($workspace) : null,
            'profiles' => $hasPro ? $this->profiles($workspace) : null,
            'connectCode' => $displays->isNotEmpty() ? $workspace->getConnectCode($user) : null,
            'cancellation' => $cancellation ? [
                'reasons' => collect(CancellationReason::cases())->map(fn ($r) => ['value' => $r->value, 'label' => $r->label(), 'prompt' => $r->detailsPrompt()])->all(),
                'urls' => [
                    'feedback' => route('billing.cancellations.feedback', $cancellation),
                    'dismiss' => route('billing.cancellations.dismiss', $cancellation),
                ],
            ] : null,
            'selfHosted' => config('settings.is_self_hosted') ? [
                'version' => config('settings.version', 'dev'),
                'appUrl' => config('app.url'),
            ] : null,
            'urls' => [
                'newDisplay' => $displays->isEmpty() ? route('setup.first-display') : route('setup.first-display', ['step' => 'room', 'new' => 1]),
                'displays' => route('displays.index'),
                'calendars' => route('calendars.index'),
                // Null for a member, who cannot open the Team page: the invite actions are left out.
                'team' => $user->can('viewMembers', $workspace) ? route('workspaces.members') : null,
                'boardsCreate' => route('boards.create'),
                'pairing' => route('setup.first-display', ['step' => 'tablet']),
                'toggleSetupStep' => route('setup-steps.toggle', ['step' => '__step__']),
                'live' => route('live.index'),
                'boards' => route('boards.index'),
                'profiles' => route('profiles.index'),
                'profilesCreate' => route('profiles.create'),
                'billing' => route('billing.index'),
                'pricing' => 'https://spacepad.io/pricing',
                'book' => route('live.index', ['book' => 1]),
            ],
        ]);
    }

    /**
     * The first boards for the overview card, and how many there are.
     *
     * @return array<string, mixed>
     */
    private function boards(Workspace $workspace): array
    {
        $boards = $workspace->boards()->orderBy('name')->get();

        return [
            'total' => $boards->count(),
            'items' => $boards->take(3)->map(fn ($board) => [
                'id' => $board->id,
                'name' => $board->name,
                'meta' => $board->show_all_displays ? 'All displays' : $board->display_count.' '.($board->display_count === 1 ? 'room' : 'rooms'),
                'public' => (bool) ($board->is_public && $board->public_token),
                'showUrl' => route('boards.show', $board),
                'editUrl' => route('boards.edit', $board),
            ])->values()->all(),
        ];
    }

    /**
     * The first profiles for the overview card, and how many there are.
     *
     * @return array<string, mixed>
     */
    private function profiles(Workspace $workspace): array
    {
        $profiles = $workspace->displayProfiles()->with('settings')->withCount('displays')->orderBy('name')->get();

        return [
            'total' => $profiles->count(),
            'items' => $profiles->take(3)->map(fn ($profile) => [
                'id' => $profile->id,
                'name' => $profile->name,
                'displays' => $profile->displays_count,
                'meta' => $this->profileMeta($profile),
                'editUrl' => route('profiles.edit', $profile),
            ])->values()->all(),
        ];
    }

    /**
     * One line on what a profile does and when it last changed: "Booking and check-in, changed
     * 2 days ago". Read from the profile's own values, so it matches its edit page.
     */
    private function profileMeta(DisplayProfile $profile): string
    {
        $values = DisplaySettingsForm::profileValues($profile);
        $features = array_keys(array_filter([
            'Booking' => $values['booking_enabled'] ?? false,
            'check-in' => $values['check_in_enabled'] ?? false,
        ]));
        $does = match (count($features)) {
            2 => 'Booking and check-in',
            1 => ucfirst($features[0]),
            default => 'Display only',
        };
        $changed = $profile->updated_at ? ', changed '.$profile->updated_at->diffForHumans() : '';

        return $does.$changed;
    }

    /**
     * Only what stops the product from working; nothing shows when nothing blocks.
     *
     * @return array<int, array<string, mixed>>
     */
    private function notices(Request $request, Workspace $workspace, Collection $displays): array
    {
        $notices = [];
        $manage = fn (array $query) => route('calendars.index', $query);

        foreach (OutlookAccount::where('workspace_id', $workspace->id)->get() as $account) {
            if ($account->permission_type === PermissionType::WRITE && $account->isBusiness() && $account->booking_method === null) {
                $notices[] = [
                    'tone' => 'warning', 'tag' => 'Action required',
                    'title' => "Choose how {$account->email} books rooms",
                    'body' => 'Booking from a display waits for this choice.',
                    'cta' => 'Choose', 'href' => $manage(['open' => 'microsoft-booking-method', 'account' => $account->id]),
                ];
            }
        }

        foreach (GoogleAccount::where('workspace_id', $workspace->id)->get() as $account) {
            if ($account->permission_type === PermissionType::WRITE && $account->isBusiness() && $account->booking_method === null) {
                $notices[] = [
                    'tone' => 'warning', 'tag' => 'Action required',
                    'title' => "Choose how {$account->email} books rooms",
                    'body' => 'Booking from a display waits for this choice.',
                    'cta' => 'Choose', 'href' => $manage(['open' => 'google-booking-method', 'account' => $account->id]),
                ];
            } elseif ($account->isBusiness() && $account->booking_method === GoogleBookingMethod::SERVICE_ACCOUNT && ! $account->service_account_file_path) {
                $notices[] = [
                    'tone' => 'warning', 'tag' => 'Action required',
                    'title' => "Upload the service account for {$account->email}",
                    'body' => 'Booking from a display needs the service account key.',
                    'cta' => 'Upload', 'href' => $manage(['open' => 'service-account', 'account' => $account->id]),
                ];
            }
        }

        array_push($notices, ...$this->calendarNotices($workspace, $displays));

        // Displays the free plan paused. The portal also opens a popup about them once per sign-in.
        $paused = $displays->filter(fn (Display $d) => $d->isPausedForPlan())->count();
        if ($paused > 0) {
            $notices[] = [
                'tone' => 'danger', 'tag' => 'Paused',
                'title' => $paused === 1 ? '1 display is paused' : "{$paused} displays are paused",
                'body' => ($workspace->pro_until !== null || $workspace->subscriptions()->exists() ? 'Pro ended for this workspace. ' : '')
                    .($workspace->displayLimit() > 1
                        ? "Your plan keeps {$workspace->displayLimit()} displays on."
                        : 'The free plan keeps your first display on.')
                    .' Upgrade and the others come back by themselves.',
                'cta' => 'Upgrade to Pro', 'href' => route('billing.index'), 'upgrade' => 'displays',
            ];
        }

        return $notices;
    }

    /**
     * Calendars that cannot be read: an account that needs signing in again, and rooms whose
     * meetings did not load for another reason (an outage, missing permissions). Rooms on an
     * account in error are counted under that account, not twice.
     *
     * @return array<int, array<string, mixed>>
     */
    private function calendarNotices(Workspace $workspace, Collection $displays): array
    {
        $notices = [];
        $inError = collect()
            ->merge(OutlookAccount::where('workspace_id', $workspace->id)->where('status', AccountStatus::ERROR)->get()->map(fn ($a) => ['outlook_account_id', $a]))
            ->merge(GoogleAccount::where('workspace_id', $workspace->id)->where('status', AccountStatus::ERROR)->get()->map(fn ($a) => ['google_account_id', $a]))
            ->merge(CalDAVAccount::where('workspace_id', $workspace->id)->where('status', AccountStatus::ERROR)->get()->map(fn ($a) => ['caldav_account_id', $a]));

        $covered = collect();
        foreach ($inError as [$column, $account]) {
            $rooms = $displays->filter(fn (Display $d) => $d->calendar && $d->calendar->{$column} === $account->id);
            $covered = $covered->merge($rooms->pluck('id'));
            $count = $rooms->count();
            $notices[] = [
                'tone' => 'danger', 'tag' => 'Action required',
                'title' => 'Sign in again to '.($account->email ?: $account->name),
                'body' => $count
                    ? ($count === 1 ? '1 room shows no meetings' : "{$count} rooms show no meetings").' until the calendar is connected again. The sign-in expired or its permissions changed.'
                    : 'The sign-in expired or its permissions changed. No room uses this calendar yet.',
                'cta' => 'Sign in again', 'href' => route('calendars.index', ['open' => 'reconnect', 'account' => $account->id]),
            ];
        }

        $failed = $displays->filter(fn (Display $d) => ! $covered->contains($d->id) && $d->calendar_id !== null && PortalEvents::failed($d));
        if ($failed->isNotEmpty()) {
            $names = $failed->take(3)->map(fn (Display $d) => $d->display_name ?: $d->name)->join(', ').($failed->count() > 3 ? ' and '.($failed->count() - 3).' more' : '');
            $notices[] = [
                'tone' => 'warning', 'tag' => 'Attention',
                'title' => $failed->count() === 1 ? "The meetings of {$names} could not be loaded" : "{$failed->count()} rooms could not load their meetings",
                'body' => ($failed->count() === 1 ? '' : "{$names}. ").'The calendar did not answer or refused access. Spacepad tries again in a few minutes; check the calendar if this stays.',
                'cta' => 'Check calendars', 'href' => route('calendars.index'),
            ];
        }

        return $notices;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function accounts(Workspace $workspace): array
    {
        $map = fn (string $label) => fn ($account) => [
            'provider' => $label,
            'email' => $account->email ?? $account->username ?? $account->name,
            'readOnly' => ($account->permission_type ?? null) === PermissionType::READ,
            'error' => ($account->status ?? null) === AccountStatus::ERROR,
        ];

        return collect()
            ->merge(OutlookAccount::where('workspace_id', $workspace->id)->get()->map($map('Microsoft 365')))
            ->merge(GoogleAccount::where('workspace_id', $workspace->id)->get()->map($map('Google')))
            ->merge(CalDAVAccount::where('workspace_id', $workspace->id)->get()->map($map('CalDAV')))
            ->values()->all();
    }
}
