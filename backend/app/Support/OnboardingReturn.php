<?php

namespace App\Support;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Brings someone back to the display setup after a detour through a calendar provider.
 *
 * The OAuth callbacks and the CalDAV form end on the dashboard. When they were started from
 * the setup, they return to the step that comes next instead.
 */
final class OnboardingReturn
{
    private const KEY = 'onboarding_return';

    public static function remember(Request $request): void
    {
        if ($request->boolean('onboarding')) {
            // Adding another display (?new=1) returns to that flow, not to the first display's.
            session([self::KEY => ['new' => $request->boolean('new')]]);
        } else {
            session()->forget(self::KEY);
        }
    }

    /**
     * The setup at the given step when the flow started there, otherwise the fallback route.
     * $query adds to the setup URL, such as the account that was just connected.
     *
     * @param  array<string, mixed>  $query
     */
    public static function redirect(string $step, string $fallbackRoute = 'dashboard', array $query = []): RedirectResponse
    {
        if ($return = session()->pull(self::KEY)) {
            $new = is_array($return) && ! empty($return['new']) ? ['new' => 1] : [];

            return redirect()->route('setup.first-display', ['step' => $step] + $new + $query);
        }

        return redirect()->route($fallbackRoute);
    }
}
