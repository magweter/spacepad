<?php

namespace App\Http\Middleware;

use App\Enums\WorkspaceRole;
use App\Models\PortalAlert;
use App\Services\Analytics\Umami;
use App\Services\FreePlanDisplayLimit;
use App\Services\FunnelTracking;
use Illuminate\Http\Request;
use Inertia\Middleware;

/**
 * Props every Inertia page gets: who is signed in, the flash messages and what this instance
 * offers, and what the upgrade dialog needs.
 */
class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'inertia';

    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user ? [
                    'name' => $user->name,
                    'email' => $user->email,
                ] : null,
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success') ?? $request->session()->get('status'),
                'error' => fn () => $request->session()->get('error'),
                'info' => fn () => $request->session()->get('info'),
                // Set when someone comes back from a successful checkout: the portal celebrates once.
                'celebrate' => fn () => $request->session()->get('celebrate'),
            ],
            // What the upgrade dialog needs, on every page with a workspace: whether this person
            // can buy Pro, or whom they should ask.
            'upgrade' => fn () => $this->upgrade($request),
            // Alerts an admin set by hand (a provider outage), drawn by the portal shell. Never while
            // someone is still getting started: in onboarding or setting up their first display.
            'alerts' => fn () => $user && $user->isOnboarded() && ! $request->routeIs('setup.first-display*')
                ? PortalAlert::forUser($user)
                : [],
            // Displays the free plan paused, for the popup that opens once per sign-in.
            'planPause' => fn () => $user && $user->isOnboarded() ? $this->planPause($request) : null,
            // GTM data layer events queued for this visit, for resources/js/funnelEvents.js.
            'funnel' => fn () => FunnelTracking::inertiaProps(),
            // Umami: which site this page belongs to, its clean path and the account pseudonym.
            'analytics' => fn () => Umami::clientConfig(),
            'app' => [
                'selfHosted' => (bool) config('settings.is_self_hosted'),
                'recaptchaSiteKey' => config('recaptchav3.sitekey') ?: null,
                'providers' => [
                    'microsoft' => (bool) config('services.microsoft.enabled'),
                    'google' => (bool) config('services.google.enabled'),
                    'caldav' => (bool) config('services.caldav.enabled'),
                ],
                'emailLogin' => ! config('settings.disable_email_login'),
            ],
        ];
    }

    /**
     * The displays the free plan paused in the selected workspace, or null when there are none.
     *
     * @return array<string, mixed>|null
     */
    private function planPause(Request $request): ?array
    {
        $workspace = $request->user()->getSelectedWorkspace();
        $freePlan = app(FreePlanDisplayLimit::class);

        if (! $workspace || $freePlan->pausedCount($workspace) === 0) {
            return null;
        }

        $paused = $workspace->displays()->where('paused_for_plan', true)->orderBy('name')->get(['id', 'name', 'display_name']);

        return [
            'workspace' => $workspace->id,
            'count' => $paused->count(),
            'names' => $paused->take(5)->map(fn ($d) => $d->display_name ?: $d->name)->values()->all(),
            // A trial or subscription that ended, as opposed to a workspace that never had Pro
            // (two free workspaces combined).
            'proEnded' => $workspace->pro_until !== null || $workspace->subscriptions()->exists(),
            'limit' => $workspace->displayLimit(),
            'displaysUrl' => route('displays.index'),
            // Signing in starts a new session, so the popup shows once after every sign-in.
            'session' => substr(hash('sha256', $request->session()->getId()), 0, 12),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function upgrade(Request $request): ?array
    {
        $user = $request->user();
        $workspace = $user?->getSelectedWorkspace();

        if (! $workspace) {
            return null;
        }

        $selfHosted = (bool) config('settings.is_self_hosted');
        $canManage = $user->can('manageBilling', $workspace);

        return [
            'hasPro' => $workspace->hasPro(),
            'mustUpgradeForDisplay' => $user->shouldUpgradeForCurrentWorkspace(),
            'canManage' => $canManage,
            'selfHosted' => $selfHosted,
            // The first checkout carries the trial; a workspace that had a subscription before
            // gets the checkout without promising one.
            'trial' => ! $selfHosted && ! $workspace->subscriptions()->exists(),
            'managers' => $canManage ? [] : $workspace->members()
                ->wherePivotIn('role', [WorkspaceRole::OWNER->value, WorkspaceRole::ADMIN->value])
                ->pluck('name')->map(fn ($name) => strtok($name, ' '))->values()->all(),
            'salesEmail' => config('settings.sales_email'),
            'urls' => [
                'checkout' => route('billing.checkout'),
                'enterprise' => route('billing.enterprise'),
                'billing' => route('billing.index'),
            ],
        ];
    }
}
