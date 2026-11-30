<?php

namespace App\Observers;

use App\Models\Workspace;
use App\Services\FreePlanDisplayLimit;

/**
 * A plan changed by hand (unlimited, invoiced by us, non-profit, Pro for a time) moves the
 * displays along: a higher limit brings paused displays back, a lower one pauses the extra ones,
 * so taking someone off Unlimited works like a subscription that ended.
 */
class WorkspaceObserver
{
    public function __construct(private FreePlanDisplayLimit $freePlan) {}

    public function updated(Workspace $workspace): void
    {
        if ($workspace->wasChanged(['is_unlimited', 'is_manually_billed', 'is_nonprofit', 'pro_until'])) {
            $this->freePlan->release($workspace);
            $this->freePlan->apply($workspace);
        }
    }
}
