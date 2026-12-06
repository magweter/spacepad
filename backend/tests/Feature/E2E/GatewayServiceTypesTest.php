<?php

use App\Services\GoogleService;
use Google\Service\Calendar\Event as GoogleEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Tests\Support\E2E\e2eDisplay;

uses(RefreshDatabase::class);

// The real gateways hand the fixture's times to the product services, which type their dates as
// Illuminate\Support\Carbon. A plain Carbon\Carbon there is a TypeError at runtime.
it('creates a Google meeting through the real gateway from the fixture route', function () {
    app()->detectEnvironment(fn () => 'local');
    $display = e2eDisplay();
    config(['e2e.secret' => 's', 'e2e.displays' => [$display->id]]);

    $google = Mockery::mock(GoogleService::class);
    $google->shouldReceive('createEvent')->once()->andReturn(new GoogleEvent(['id' => 'g1']));
    app()->instance(GoogleService::class, $google);

    $this->postJson("/e2e/displays/{$display->id}/provider-events", [
        'title' => 'E2E-types', 'start' => now()->toIso8601String(), 'end' => now()->addHour()->toIso8601String(),
    ], ['X-E2E-Secret' => 's'])->assertCreated()->assertJsonPath('id', 'g1');
});
