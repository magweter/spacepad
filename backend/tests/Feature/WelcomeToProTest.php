<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

/**
 * Coming back from a checkout is a moment: the dashboard opens with a welcome dialog, and the
 * workspace's plan shows as a label from then on.
 */
test('coming back from a checkout opens the welcome dialog once', function () {
    $user = User::factory()->active()->create();

    $this->actingAs($user)->get(route('billing.thanks'))
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('celebrate', 'pro');

    $this->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('flash.celebrate', 'pro'));

    $this->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('flash.celebrate', null));
});

test('switching to yearly is not celebrated as a new purchase', function () {
    $user = User::factory()->active()->create();

    $this->actingAs($user)->get(route('billing.thanks', ['switched' => 1]))
        ->assertSessionMissing('celebrate');
});

test('the shell labels the plan as free, Pro, Non-profit or Enterprise', function () {
    config()->set('settings.is_self_hosted', false);
    $user = User::factory()->active()->create();
    $workspace = $user->primaryWorkspace();
    $tier = fn () => $this->actingAs($user)->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->has('shell.tier'))
        ->viewData('page')['props']['shell']['tier'];

    expect($tier())->toBe('free');

    $workspace->update(['is_nonprofit' => true]);
    expect($tier())->toBe('nonprofit');

    $workspace->update(['is_nonprofit' => false, 'is_unlimited' => true]);
    expect($tier())->toBe('pro');

    $workspace->update(['plan_label' => 'enterprise']);
    expect($tier())->toBe('enterprise');
});
