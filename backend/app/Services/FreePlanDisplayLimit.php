<?php

namespace App\Services;

use App\Enums\DisplayStatus;
use App\Models\Display;
use App\Models\Workspace;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The free plan has one active display per workspace, a non-profit three (Workspace::displayLimit).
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
     * How many displays may be live in this workspace on the cloud, or null when there is no
     * limit (paid Pro, and every self-hosted instance).
     */
    public function limit(Workspace $workspace): ?int
    {
        return config('settings.is_self_hosted') ? null : $workspace->displayLimit();
    }

    /**
     * Whether a display limit holds for this workspace right now: the free plan (one display) or
     * a non-profit (three).
     */
    public function applies(Workspace $workspace): bool
    {
        return $this->limit($workspace) !== null;
    }

    /**
     * Keep the oldest live displays up to the limit, pause the others.
     *
     * @return int how many displays were paused now
     */
    public function apply(Workspace $workspace): int
    {
        $limit = $this->limit($workspace);
        if ($limit === null) {
            return 0;
        }

        $extra = $this->live($workspace)->skip($limit);

        foreach ($extra as $display) {
            $display->update(['status' => DisplayStatus::DEACTIVATED, 'paused_for_plan' => true]);
        }

        if ($extra->isNotEmpty()) {
            logger()->info('Free plan: displays paused', [
                'workspace_id' => $workspace->id,
                'limit' => $limit,
                'display_ids' => $extra->pluck('id')->values()->all(),
            ]);
        }

        return $extra->count();
    }

    /**
     * Bring back the displays the plan paused, as far as the limit allows: all of them once the
     * workspace has paid Pro, up to three for a non-profit. Oldest first. Displays paused by hand
     * stay paused.
     *
     * @return int how many displays came back
     */
    public function release(Workspace $workspace): int
    {
        $limit = $this->limit($workspace);
        $room = $limit === null ? PHP_INT_MAX : max(0, $limit - $this->live($workspace)->count());

        if ($room === 0) {
            return 0;
        }

        $waiting = $workspace->displays()
            ->where('paused_for_plan', true)
            ->withCount('devices')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->take($room);

        foreach ($waiting as $display) {
            $display->update(['status' => $this->resumedStatus($display), 'paused_for_plan' => false]);
        }

        return $waiting->count();
    }

    /**
     * Bring back a paused display. When the workspace is at its limit, the most recently created
     * live display is paused to make room.
     */
    public function makeActive(Display $display): void
    {
        $workspace = $display->workspace;

        if (! $workspace || ! $display->isPausedForPlan()) {
            return;
        }

        $limit = $this->limit($workspace);

        DB::transaction(function () use ($workspace, $display, $limit) {
            $live = $this->live($workspace);
            if ($limit !== null && $live->count() >= $limit) {
                $live->skip($limit - 1)->each(fn (Display $d) => $d->update(['status' => DisplayStatus::DEACTIVATED, 'paused_for_plan' => true]));
            }

            $display->loadCount('devices');
            $display->update(['status' => $this->resumedStatus($display), 'paused_for_plan' => false]);
        });
    }

    /**
     * Whether the workspace already has as many live displays as its plan allows, not counting
     * this one.
     */
    public function hasOtherLiveDisplay(Display $display): bool
    {
        $workspace = $display->workspace;
        $limit = $workspace ? $this->limit($workspace) : null;

        return $limit !== null
            && $workspace->displays()
                ->whereKeyNot($display->id)
                ->whereIn('status', self::liveStatuses())
                ->count() >= $limit;
    }

    /**
     * How many displays the plan has paused in this workspace, while a limit holds.
     */
    public function pausedCount(Workspace $workspace): int
    {
        return $this->applies($workspace) ? $workspace->displays()->where('paused_for_plan', true)->count() : 0;
    }

    /**
     * The live displays, oldest first.
     *
     * @return Collection<int, Display>
     */
    private function live(Workspace $workspace): Collection
    {
        return $workspace->displays()
            ->whereIn('status', self::liveStatuses())
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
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
