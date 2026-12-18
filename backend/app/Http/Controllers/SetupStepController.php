<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Ticks a step of the overview's "Finish setup" list off by hand, or back on. The list counts a
 * ticked step as done, so a workspace that will never invite a teammate or make a board can
 * finish the list and see it go away.
 */
class SetupStepController extends Controller
{
    /** The steps the list shows, which are the ones that can be ticked off. */
    public const STEPS = ['display', 'tablet', 'teammate', 'board'];

    public function toggle(Request $request, string $step): RedirectResponse
    {
        abort_unless(in_array($step, self::STEPS, true), 404);

        $workspace = $request->user()->getSelectedWorkspace();
        abort_unless($workspace !== null, 404);

        $skipped = collect($workspace->skipped_setup_steps ?? []);
        $skipped = $skipped->contains($step) ? $skipped->reject(fn ($s) => $s === $step) : $skipped->push($step);

        $workspace->forceFill(['skipped_setup_steps' => $skipped->values()->all()])->save();

        return back();
    }
}
