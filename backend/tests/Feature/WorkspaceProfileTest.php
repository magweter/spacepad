<?php

use App\Enums\OnboardingQuestion;
use App\Enums\UsageType;
use App\Models\Display;
use App\Models\User;
use App\Models\Workspace;
use App\Services\OnboardingAnswers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['settings.is_self_hosted' => false]);
});

/**
 * How many rooms and what the workspace used before are asked in the onboarding only. The overview
 * never asks existing customers; the answers land in onboarding_answers and reach the analytics.
 */

/**
 * @return array{0: Workspace, 1: User}
 */
function businessWorkspaceWithDisplay(): array
{
    $owner = User::factory()->active()->create(['usage_type' => UsageType::BUSINESS]);
    $workspace = $owner->primaryWorkspace();
    Display::factory()->create(['user_id' => $owner->id, 'workspace_id' => $workspace->id]);

    return [$workspace, $owner];
}

test('the overview never asks the profile questions, also not after the first display', function () {
    [, $owner] = businessWorkspaceWithDisplay();

    $this->actingAs($owner)->get(route('dashboard'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->missing('profileCard'));
});

test('the latest answers reach the analytics snapshot, with the room range as numbers', function () {
    foreach ([
        '2026_05_30_000001_create_analytics_tables.php',
        '2026_05_30_000003_add_subscription_columns_to_analytics_instances.php',
        '2026_07_05_000001_create_billing_changes_table.php',
        '2026_08_04_000002_add_workspace_to_billing_changes.php',
        '2026_08_05_000002_make_billing_change_mrr_nullable.php',
        '2026_08_05_000003_create_analytics_workspaces_table.php',
        '2026_11_01_000003_add_profile_and_cancellation_to_analytics_workspaces.php',
    ] as $file) {
        (require database_path("migrations/{$file}"))->up();
    }

    [$workspace, $owner] = businessWorkspaceWithDisplay();
    OnboardingAnswers::store($workspace, $owner, OnboardingQuestion::ROOMS, '25+', null, 'onboarding');
    OnboardingAnswers::store($workspace, $owner, OnboardingQuestion::PREVIOUS_SOLUTION, 'other', 'Meetio', 'onboarding');

    $this->artisan('app:refresh-analytics')->assertSuccessful();

    $row = DB::table('analytics_workspaces')->where('workspace_id', $workspace->id)->first();
    expect($row->rooms_estimate)->toBe('25+')
        ->and((int) $row->rooms_min)->toBe(26)
        ->and($row->rooms_max)->toBeNull()
        ->and($row->previous_solution)->toBe('other')
        ->and($row->previous_solution_other)->toBe('Meetio');
});
