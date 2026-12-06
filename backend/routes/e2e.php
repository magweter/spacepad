<?php

use App\Http\Controllers\E2E\FaultController;
use App\Http\Controllers\E2E\PortalFixtureController;
use App\Http\Controllers\E2E\ProviderEventController;
use App\Http\Middleware\E2ESecret;
use Illuminate\Support\Facades\Route;

/*
 * Fixture routes for the end-to-end release tests. Inert unless the app runs locally with
 * E2E_SECRET set (see E2ESecret).
 */
Route::prefix('e2e')->middleware(['api', E2ESecret::class])->group(function () {
    Route::get('ping', fn () => response()->json(['ok' => true]));

    Route::get('displays/{display}/provider-events', [ProviderEventController::class, 'index']);
    Route::post('displays/{display}/provider-events', [ProviderEventController::class, 'store']);
    Route::patch('displays/{display}/provider-events/{eventId}', [ProviderEventController::class, 'update']);
    Route::delete('displays/{display}/provider-events', [ProviderEventController::class, 'destroyTitled']);
    Route::delete('displays/{display}/provider-events/{eventId}', [ProviderEventController::class, 'destroy']);

    Route::post('displays/{display}/connect-code', [PortalFixtureController::class, 'connectCode']);
    Route::post('displays/{display}/portal-book', [PortalFixtureController::class, 'book']);
    Route::get('displays/{display}/portal-schedule', [PortalFixtureController::class, 'schedule']);
    Route::put('displays/{display}/settings', [PortalFixtureController::class, 'settings']);
    Route::post('displays/{display}/settings/restore', [PortalFixtureController::class, 'restoreSettings']);
    Route::post('displays/{display}/pause', [PortalFixtureController::class, 'pause']);
    Route::post('displays/{display}/unpause', [PortalFixtureController::class, 'unpause']);
    Route::get('displays/{display}/room-status', [PortalFixtureController::class, 'roomStatus']);
    Route::get('displays/{display}/account-status', [PortalFixtureController::class, 'accountStatus']);

    Route::post('displays/{display}/break-token', [FaultController::class, 'breakToken']);
    Route::post('displays/{display}/restore-token', [FaultController::class, 'restoreToken']);
    Route::post('maintenance/{state}', [FaultController::class, 'maintenance'])->whereIn('state', ['on', 'off']);
    Route::post('cleanup', [FaultController::class, 'cleanup']);
});
