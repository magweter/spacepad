<?php

namespace App\Services\Analytics;

use Illuminate\Support\Str;

/**
 * Which pages analytics may see, shared by GTM and Umami.
 *
 * The funnel is the way from first visit to a paying workspace. A board on a wall reloads on
 * a timer all day: one tv would outweigh every real visitor, so screens are never tracked.
 * Admin pages are us looking at customer data.
 */
final class TrackedPages
{
    public const FUNNEL = 'funnel';

    public const APP = 'app';

    /**
     * Route name patterns that make up the funnel from first visit to conversion.
     */
    private const FUNNEL_ROUTES = [
        'login',
        'login.store',
        'register',
        'register.*',
        'invitations.*',
        'onboarding',
        'onboarding.*',
        'billing.*',
    ];

    /**
     * What a screen on a wall loads, and admin: never in any analytics.
     */
    private const SCREEN_ROUTES = [
        'boards.show',
        'boards.public',
        'boards.public.*',
        'boards.images.*',
        'displays.images',
        'profiles.images',
        'admin.*',
    ];

    /**
     * GTM is an acquisition tool only, so it also stays away from the pages where boards and
     * displays are managed. Unchanged from before Umami.
     */
    private const GTM_UNTRACKED_ROUTES = [
        'boards.*',
        'displays.*',
        'profiles.images',
        'admin.*',
    ];

    public static function isUntrackedForGtm(?string $route): bool
    {
        return $route !== null && Str::is(self::GTM_UNTRACKED_ROUTES, $route);
    }

    public static function isScreen(?string $route): bool
    {
        return $route !== null && Str::is(self::SCREEN_ROUTES, $route);
    }

    public static function isFunnel(?string $route): bool
    {
        return $route !== null && Str::is(self::FUNNEL_ROUTES, $route);
    }

    /**
     * Where a page belongs: the funnel, everyday use of the app by a signed-in person, or
     * nowhere.
     */
    public static function kind(?string $route, bool $signedIn): ?string
    {
        if ($route === null || self::isScreen($route)) {
            return null;
        }

        if (self::isFunnel($route)) {
            return self::FUNNEL;
        }

        return $signedIn ? self::APP : null;
    }
}
