<?php

beforeEach(function () {
    app()->detectEnvironment(fn () => 'local');
    config(['e2e.secret' => 'test-secret']);
});

it('404s when the secret is empty', function () {
    config(['e2e.secret' => '']);

    $this->getJson('/e2e/ping', ['X-E2E-Secret' => ''])->assertNotFound();
});

it('404s outside local', function () {
    app()->detectEnvironment(fn () => 'production');

    $this->getJson('/e2e/ping', ['X-E2E-Secret' => 'test-secret'])->assertNotFound();
});

it('403s on a wrong secret', function () {
    $this->getJson('/e2e/ping', ['X-E2E-Secret' => 'wrong'])->assertForbidden();
});

it('403s without the header', function () {
    $this->getJson('/e2e/ping')->assertForbidden();
});

it('pings with the right secret', function () {
    $this->getJson('/e2e/ping', ['X-E2E-Secret' => 'test-secret'])->assertOk()->assertExactJson(['ok' => true]);
});
