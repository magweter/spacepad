<?php

namespace App\Services;

use App\Enums\FunnelStep;
use App\Models\Workspace;
use App\Services\Analytics\TrackedPages;
use Spatie\GoogleTagManager\GoogleTagManagerFacade as GoogleTagManager;

/**
 * Decides where Google Tag Manager loads, and reports the milestones on the way to a paid
 * subscription to it. Umami is separate: see App\Services\Analytics\Umami.
 *
 * GTM used to load on every page that extends the blank layout, which made the numbers
 * unusable: a board hangs on a wall and reloads all day, so one tv produced more pageviews
 * and sessions than every real visitor combined. GTM is an acquisition tool here, not a
 * product-usage tool, so it loads on the funnel from landing to conversion and stays out of
 * everyday use of the app.
 *
 * Milestones between signup and payment are reported as events instead of pageviews. They
 * happen on pages that are not tracked, so they are pushed onto the data layer and the page
 * that renders them turns the scripts on for that one request.
 */
final class FunnelTracking
{
    /**
     * Whether the GTM snippets belong on the page currently being rendered.
     */
    public static function shouldRenderScripts(): bool
    {
        if (! self::gtmEnabled()) {
            return false;
        }

        $route = request()->route()?->getName();

        if (TrackedPages::isUntrackedForGtm($route)) {
            return false;
        }

        // A milestone fired on a POST arrives here after a redirect, on a page that is not
        // itself part of the funnel. Loading GTM for that one request is the whole point of
        // the event, so it wins over the route list.
        if (self::hasQueuedEvents()) {
            return true;
        }

        return TrackedPages::isFunnel($route);
    }

    /**
     * The data layer events for an Inertia response, or null when there are none.
     *
     * A visit inside the portal swaps the page without reloading it, so the GTM snippet in the
     * layout never sees a milestone that lands on such a visit. The client pushes these onto
     * the data layer after every visit (resources/js/funnelEvents.js).
     *
     * @return array{dataLayer: array<int, array<string, mixed>>}|null
     */
    public static function inertiaProps(): ?array
    {
        if (! self::gtmEnabled()) {
            return null;
        }

        $dataLayer = GoogleTagManager::getPushData()->map(fn ($item) => $item->toArray())->values()->all();

        return $dataLayer === [] ? null : ['dataLayer' => $dataLayer];
    }

    /**
     * The first calendar account in a workspace: the step where the product starts working.
     *
     * Only the first one counts, and only a genuinely new account — reconnecting the single
     * account a workspace already has is not a funnel step.
     */
    public static function calendarConnected(?Workspace $workspace, bool $isNewAccount): void
    {
        if (! $workspace || ! $isNewAccount || self::calendarAccountCount($workspace) > 1) {
            return;
        }

        Funnel::recordOnce(FunnelStep::CALENDAR_CONNECTED, $workspace, auth()->user());

        GoogleTagManager::flashPush(['event' => 'calendar_connected']);
    }

    /**
     * The first display in a workspace.
     */
    public static function displayCreated(?Workspace $workspace): void
    {
        if (! $workspace || $workspace->displays()->count() > 1) {
            return;
        }

        Funnel::recordOnce(FunnelStep::DISPLAY_CREATED, $workspace, auth()->user());

        GoogleTagManager::flashPush(['event' => 'display_created']);
    }

    /**
     * The first tablet paired: activation, and the last step before anyone pays.
     *
     * Pairing happens on the tablet against the API, where there is no browser session to
     * push to, so this is picked up the next time the dashboard is opened. "First" is read
     * from the data rather than stored: one device in the workspace, paired in the last hour.
     * A session key stops it repeating while the person keeps refreshing the dashboard.
     */
    public static function devicePaired(?Workspace $workspace): void
    {
        if (! $workspace) {
            return;
        }

        $sessionKey = "funnel.device_paired.{$workspace->id}";

        if (session()->has($sessionKey)) {
            return;
        }

        $devices = $workspace->devices()->get(['id', 'created_at']);

        if ($devices->count() !== 1 || $devices->first()->created_at->lt(now()->subHour())) {
            return;
        }

        session()->put($sessionKey, true);

        // push() rather than flashPush(): the dashboard is rendering right now.
        GoogleTagManager::push(['event' => 'device_paired']);
    }

    /**
     * Whether anything is waiting on the data layer for this request.
     */
    private static function hasQueuedEvents(): bool
    {
        return GoogleTagManager::getPushData()->isNotEmpty()
            || GoogleTagManager::getDataLayer()->toArray() !== [];
    }

    private static function gtmEnabled(): bool
    {
        return config('googletagmanager.enabled') && filled(config('googletagmanager.id'));
    }

    private static function calendarAccountCount(Workspace $workspace): int
    {
        return $workspace->googleAccounts()->count()
            + $workspace->outlookAccounts()->count()
            + $workspace->caldavAccounts()->count();
    }
}
