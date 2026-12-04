<?php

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
    Route::delete('displays/{display}/provider-events/{eventId}', [ProviderEventController::class, 'destroy']);
});
