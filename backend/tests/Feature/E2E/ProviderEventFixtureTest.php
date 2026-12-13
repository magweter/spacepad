<?php

use App\E2E\GoogleGateway;
use App\E2E\OutlookGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\E2E\FakeProviderGateway;

use function Tests\Support\E2E\e2eDisplay;

uses(RefreshDatabase::class);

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

it('deletes the organiser copies of an E2E title', function () {
    $this->gateway->own['a'] = ['id' => 'a', 'title' => 'E2E-r-5', 'start' => '', 'end' => '', 'allDay' => false];
    $this->gateway->own['b'] = ['id' => 'b', 'title' => 'E2E-r-6', 'start' => '', 'end' => '', 'allDay' => false];

    $this->deleteJson("/e2e/displays/{$this->display->id}/provider-events?title=E2E-r-5", [], $this->h)->assertOk()->assertJsonPath('deleted', 1);

    expect(array_keys($this->gateway->own))->toBe(['b']);
});

it('refuses to delete by a title without the prefix', function () {
    $this->gateway->own['b'] = ['id' => 'b', 'title' => 'Board', 'start' => '', 'end' => '', 'allDay' => false];

    $this->deleteJson("/e2e/displays/{$this->display->id}/provider-events?title=Board", [], $this->h)->assertUnprocessable();

    expect(array_keys($this->gateway->own))->toBe(['b']);
});
