<?php

use App\Enums\DisplayStatus;
use App\Models\Display;
use App\Models\User;
use App\Models\Workspace;
use App\Services\FreePlanDisplayLimit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['settings.is_self_hosted' => false]);
    $this->owner = User::factory()->active()->create();
    $this->workspace = $this->owner->primaryWorkspace();
});

function liveDisplays(Workspace $workspace, User $owner, int $count): array
{
    return collect(range(1, $count))->map(function (int $i) use ($workspace, $owner) {
        $display = Display::factory()->create(['user_id' => $owner->id, 'workspace_id' => $workspace->id, 'status' => DisplayStatus::ACTIVE]);
        $display->forceFill(['created_at' => now()->subDays(100 - $i)])->saveQuietly();

        return $display;
    })->all();
}

test('a non-profit has Pro with up to three displays, and a fourth asks to upgrade', function () {
    $this->workspace->update(['is_nonprofit' => true]);
    liveDisplays($this->workspace, $this->owner, 2);

    expect($this->workspace->fresh()->hasPro())->toBeTrue()
        ->and($this->workspace->fresh()->displayLimit())->toBe(3)
        ->and($this->owner->fresh()->shouldUpgradeForCurrentWorkspace())->toBeFalse();

    liveDisplays($this->workspace, $this->owner, 1);

    expect($this->owner->fresh()->shouldUpgradeForCurrentWorkspace())->toBeTrue();
});

test('a non-profit with more than three displays keeps the oldest three on', function () {
    [$a, $b, $c, $d, $e] = liveDisplays($this->workspace, $this->owner, 5);

    $this->workspace->update(['is_nonprofit' => true]);

    expect($a->fresh()->status)->toBe(DisplayStatus::ACTIVE)
        ->and($c->fresh()->status)->toBe(DisplayStatus::ACTIVE)
        ->and($d->fresh()->isPausedForPlan())->toBeTrue()
        ->and($e->fresh()->isPausedForPlan())->toBeTrue();
});

test('moving from the free plan to non-profit brings paused displays back up to three', function () {
    [$a, $b, $c, $d] = liveDisplays($this->workspace, $this->owner, 4);
    app(FreePlanDisplayLimit::class)->apply($this->workspace);
    expect($b->fresh()->isPausedForPlan())->toBeTrue();

    $this->workspace->update(['is_nonprofit' => true]);

    // Without a tablet they come back as ready, not active.
    expect($b->fresh()->status)->toBe(DisplayStatus::READY)
        ->and($c->fresh()->status)->toBe(DisplayStatus::READY)
        ->and($d->fresh()->isPausedForPlan())->toBeTrue();
});

test('Pro for a time gives Pro without a limit until the date, then the free plan', function () {
    [$a, $b] = liveDisplays($this->workspace, $this->owner, 2);
    $this->workspace->update(['pro_until' => now()->addDays(14)]);

    expect($this->workspace->fresh()->hasPro())->toBeTrue()
        ->and($this->workspace->fresh()->displayLimit())->toBeNull()
        ->and($this->workspace->fresh()->billingStatus())->toBe('granted');

    $this->travel(15)->days();

    expect($this->workspace->fresh()->hasPro())->toBeFalse();

    $this->artisan('app:free-plan-displays', ['--sync' => true])->assertSuccessful();

    expect($a->fresh()->status)->toBe(DisplayStatus::ACTIVE)
        ->and($b->fresh()->isPausedForPlan())->toBeTrue();
});

test('taking a workspace off Unlimited pauses its extra displays', function () {
    $this->workspace->update(['is_unlimited' => true]);
    [$a, $b] = liveDisplays($this->workspace, $this->owner, 2);

    $this->workspace->update(['is_unlimited' => false]);

    expect($a->fresh()->status)->toBe(DisplayStatus::ACTIVE)
        ->and($b->fresh()->isPausedForPlan())->toBeTrue();
});

test('an admin sets non-profit, Pro for a time and the agreed plan label', function () {
    $admin = User::factory()->active()->create(['is_admin' => true]);

    $this->actingAs($admin)->post(route('admin.workspaces.billing', $this->workspace), [
        'billing_mode' => 'granted', 'pro_until' => now()->addDays(30)->format('Y-m-d'), 'plan_label' => 'enterprise',
    ])->assertSessionHas('success');

    $workspace = $this->workspace->fresh();
    expect($workspace->pro_until->isSameDay(now()->addDays(30)))->toBeTrue()
        ->and($workspace->plan_label)->toBe('enterprise')
        ->and($workspace->is_nonprofit)->toBeFalse();

    $this->actingAs($admin)->post(route('admin.workspaces.billing', $this->workspace), ['billing_mode' => 'nonprofit'])
        ->assertSessionHas('success');

    expect($this->workspace->fresh()->is_nonprofit)->toBeTrue()
        ->and($this->workspace->fresh()->pro_until)->toBeNull()
        ->and($this->workspace->fresh()->plan_label)->toBeNull();

    $this->actingAs($admin)->get(route('admin.workspaces.show', $this->workspace))
        ->assertInertia(fn (Assert $page) => $page->where('workspace.plan.key', 'nonprofit')->where('billing.mode', 'nonprofit'));
});

test('Pro for a time needs a date, and the label only takes known plans', function () {
    $admin = User::factory()->active()->create(['is_admin' => true]);

    $this->actingAs($admin)->post(route('admin.workspaces.billing', $this->workspace), ['billing_mode' => 'granted'])
        ->assertSessionHasErrors('pro_until');
    $this->actingAs($admin)->post(route('admin.workspaces.billing', $this->workspace), ['billing_mode' => 'lemon_squeezy', 'plan_label' => 'gold'])
        ->assertSessionHasErrors('plan_label');
});

test('the billing page tells a non-profit what it has and still offers paid Pro', function () {
    $this->workspace->update(['is_nonprofit' => true]);

    $this->actingAs($this->owner)->get(route('billing.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('billing.grant.kind', 'nonprofit')
            ->where('billing.grant.displays', 3)
            ->where('billing.state', 'checkout'));
});
