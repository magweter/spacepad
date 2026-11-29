<?php

namespace App\Services;

use App\Enums\DisplayStatus;
use App\Models\Display;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * The free plan has one active display per workspace.
 *
 * Creating a second display already needs Pro, so a free workspace only ends up with more
 * than one when it gets them some other way: a trial or subscription that ended, or two
 * workspaces that were combined. The extra displays are then paused, marked paused_for_plan
 * so they are told apart from displays someone paused by hand, and come back on their own
 * once the workspace has Pro again.
 *
 * apply() is safe to run again and again: it only ever pauses what is live beyond the first
 * display. Callers decide when it runs (trial or subscription ended, a merge, the scheduled
 * catch-up); it does not look at history, so a workspace that has been free for years would
 * get its extra displays paused too.
 */
class FreePlanDisplayLimit
{
    /**
     * Statuses of a display that is in use, as opposed to paused.
     *
     * @return array<int, DisplayStatus>
     */
    public static function liveStatuses(): array
    {
        return [DisplayStatus::READY, DisplayStatus::ACTIVE, DisplayStatus::ERROR];
    }

    /**
     * Whether the one-display rule holds for this workspace right now.
     */
    public function applies(Workspace $workspace): bool
    {
        return ! config('settings.is_self_hosted') && ! $workspace->hasPro();
    }

    /**
     * Keep the oldest live display, pause the others.
     *
     * @return int how many displays were paused now
     */
    public function apply(Workspace $workspace): int
    {
        if (! $this->applies($workspace)) {
            return 0;
        }

        $extra = $workspace->displays()
            ->whereIn('status', self::liveStatuses())
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->skip(1);

        foreach ($extra as $display) {
            $display->update(['status' => DisplayStatus::DEACTIVATED, 'paused_for_plan' => true]);
        }

        if ($extra->isNotEmpty()) {
            logger()->info('Free plan: displays paused', [
                'workspace_id' => $workspace->id,
                'display_ids' => $extra->pluck('id')->values()->all(),
            ]);
        }

        return $extra->count();
    }

    /**
     * Bring back every display the free plan paused, once the workspace has Pro. Displays paused
     * by hand stay paused.
     *
     * @return int how many displays came back
     */
    public function release(Workspace $workspace): int
    {
        if ($this->applies($workspace)) {
            return 0;
        }

        $waiting = $workspace->displays()
            ->where('paused_for_plan', true)
            ->withCount('devices')
            ->get();

        foreach ($waiting as $display) {
            $display->update(['status' => $this->resumedStatus($display), 'paused_for_plan' => false]);
        }

        return $waiting->count();
    }

    /**
     * Swap which display is the free one: the chosen display comes back, the live one is paused.
     */
    public function makeActive(Display $display): void
    {
        $workspace = $display->workspace;

        if (! $workspace || ! $display->isPausedForPlan()) {
            return;
        }

        if (! $this->applies($workspace)) {
            $this->release($workspace);

            return;
        }

        DB::transaction(function () use ($workspace, $display) {
            $workspace->displays()
                ->whereIn('status', self::liveStatuses())
                ->update(['status' => DisplayStatus::DEACTIVATED, 'paused_for_plan' => true]);

            $display->loadCount('devices');
            $display->update(['status' => $this->resumedStatus($display), 'paused_for_plan' => false]);
        });
    }

    /**
     * Whether a free workspace already has its one live display, other than this one.
     */
    public function hasOtherLiveDisplay(Display $display): bool
    {
        return $display->workspace
            && $this->applies($display->workspace)
            && $display->workspace->displays()
                ->whereKeyNot($display->id)
                ->whereIn('status', self::liveStatuses())
                ->exists();
    }

    /**
     * How many displays the free plan has paused in this workspace, while it is on the free plan.
     */
    public function pausedCount(Workspace $workspace): int
    {
        return $this->applies($workspace) ? $workspace->displays()->where('paused_for_plan', true)->count() : 0;
    }

    /**
     * A display that has a tablet on it is active, one without is still waiting to be set up.
     */
    private function resumedStatus(Display $display): DisplayStatus
    {
        $devices = $display->devices_count ?? $display->devices()->count();

        return $devices > 0 ? DisplayStatus::ACTIVE : DisplayStatus::READY;
    }
}
