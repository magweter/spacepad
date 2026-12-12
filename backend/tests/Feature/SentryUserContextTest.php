<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Sentry\State\HubInterface;
use Sentry\State\Scope;

uses(RefreshDatabase::class);

test('errors carry the signed-in user id and nothing else about them', function () {
    $user = User::factory()->active()->create();

    $this->actingAs($user)->get('/');

    $sentryUser = null;
    app(HubInterface::class)->configureScope(function (Scope $scope) use (&$sentryUser) {
        $sentryUser = $scope->getUser();
    });

    expect($sentryUser?->getId())->toBe((string) $user->id)
        ->and($sentryUser?->getEmail())->toBeNull()
        ->and($sentryUser?->getIpAddress())->toBeNull();
});
