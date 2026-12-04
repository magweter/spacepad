<?php

use App\E2E\GoogleGateway;
use App\E2E\OutlookGateway;
use App\E2E\ProviderGateway;
use App\Models\Calendar;
use App\Models\Display;
use App\Models\GoogleAccount;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** Records what the fixture asks of a provider, and serves a fixed calendar. */
class FakeProviderGateway implements ProviderGateway
{
    public array $calls = [];

    /** @var array<string, array> organizer-side events by id */
    public array $own = [];

    public function create(Display $display, string $title, Carbon $start, Carbon $end, bool $allDay = false): string
    {
        $id = 'ev'.(count($this->own) + 1);
        $this->own[$id] = ['id' => $id, 'title' => $title, 'start' => $start->toIso8601String(), 'end' => $end->toIso8601String(), 'allDay' => $allDay];
        $this->calls[] = ['create', $title, $allDay];

        return $id;
    }

    public function get(Display $display, string $eventId): ?array
    {
        return $this->own[$eventId] ?? null;
    }

    public function update(Display $display, string $eventId, ?string $title, ?Carbon $start, ?Carbon $end): void
    {
        $this->calls[] = ['update', $eventId, $title];
        if ($title !== null) {
            $this->own[$eventId]['title'] = $title;
        }
    }

    public function delete(Display $display, string $eventId): void
    {
        $this->calls[] = ['delete', $eventId];
        unset($this->own[$eventId]);
    }

    public function list(Display $display, Carbon $from, Carbon $to): array
    {
        return array_values($this->own);
    }

    public function listOwn(Display $display, Carbon $from, Carbon $to): array
    {
        return array_values($this->own);
    }
}

function e2eDisplay(): Display
{
    $user = User::factory()->active()->create();
    $workspace = $user->primaryWorkspace();
    $account = GoogleAccount::factory()->create(['user_id' => $user->id, 'workspace_id' => $workspace->id]);
    $calendar = Calendar::factory()->create(['user_id' => $user->id, 'workspace_id' => $workspace->id, 'google_account_id' => $account->id, 'outlook_account_id' => null]);

    return Display::factory()->create(['user_id' => $user->id, 'workspace_id' => $workspace->id, 'calendar_id' => $calendar->id]);
}

beforeEach(function () {
    app()->detectEnvironment(fn () => 'local');
    $this->display = e2eDisplay();
    config(['e2e.secret' => 's', 'e2e.displays' => [$this->display->id]]);
    $this->gateway = new FakeProviderGateway;
    app()->instance(GoogleGateway::class, $this->gateway);
    app()->instance(OutlookGateway::class, $this->gateway);
    $this->h = ['X-E2E-Secret' => 's'];
});

it('refuses a display outside the E2E list', function () {
    $other = e2eDisplay();

    $this->postJson("/e2e/displays/{$other->id}/provider-events", ['title' => 'E2E-1', 'start' => now(), 'end' => now()->addHour()], $this->h)
        ->assertNotFound();

    expect($this->gateway->calls)->toBe([]);
});

it('refuses a title without the E2E- prefix', function () {
    $this->postJson("/e2e/displays/{$this->display->id}/provider-events", ['title' => 'Board meeting', 'start' => now(), 'end' => now()->addHour()], $this->h)
        ->assertUnprocessable();

    expect($this->gateway->calls)->toBe([]);
});

it('refuses to update or delete a provider event whose title lacks E2E-', function () {
    $this->gateway->own['real'] = ['id' => 'real', 'title' => 'Board meeting', 'start' => '', 'end' => '', 'allDay' => false];

    $this->patchJson("/e2e/displays/{$this->display->id}/provider-events/real", ['title' => 'E2E-x'], $this->h)->assertUnprocessable();
    $this->deleteJson("/e2e/displays/{$this->display->id}/provider-events/real", [], $this->h)->assertUnprocessable();

    expect($this->gateway->calls)->toBe([])
        ->and($this->gateway->own)->toHaveKey('real');
});

it('refuses renaming an E2E meeting to a name without the prefix', function () {
    $this->gateway->own['ev9'] = ['id' => 'ev9', 'title' => 'E2E-9', 'start' => '', 'end' => '', 'allDay' => false];

    $this->patchJson("/e2e/displays/{$this->display->id}/provider-events/ev9", ['title' => 'Real name'], $this->h)->assertUnprocessable();
});

it('creates, updates, lists and deletes through the gateway', function () {
    $base = "/e2e/displays/{$this->display->id}/provider-events";

    $id = $this->postJson($base, ['title' => 'E2E-r-1', 'start' => now()->toIso8601String(), 'end' => now()->addHour()->toIso8601String(), 'allDay' => true], $this->h)
        ->assertCreated()->json('id');
    $this->patchJson("{$base}/{$id}", ['title' => 'E2E-r-2', 'start' => now()->addHour()->toIso8601String(), 'end' => now()->addHours(2)->toIso8601String()], $this->h)->assertOk();
    $listed = $this->getJson($base.'?from='.urlencode(now()->subDay()->toIso8601String()).'&to='.urlencode(now()->addDay()->toIso8601String()), $this->h)
        ->assertOk()->json('events');
    $this->deleteJson("{$base}/{$id}", [], $this->h)->assertOk();

    expect($listed)->toHaveCount(1)
        ->and($listed[0]['title'])->toBe('E2E-r-2')
        ->and($this->gateway->calls)->toBe([['create', 'E2E-r-1', true], ['update', $id, 'E2E-r-2'], ['delete', $id]])
        ->and($this->gateway->own)->toBe([]);
});
