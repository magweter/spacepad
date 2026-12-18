<?php

use App\Http\Controllers\API\Auth\AuthController;
use App\Http\Controllers\API\Cloud\InstanceController;
use App\Http\Controllers\API\DeviceController;
use App\Http\Controllers\API\DisplayController;
use App\Http\Controllers\API\EventController;
use App\Http\Controllers\GoogleWebhookController;
use App\Http\Controllers\OutlookWebhookController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function () {
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:device_pairing');
});

Route::middleware(['auth:sanctum', 'user.update-last-activity'])->group(function () {
    Route::get('devices/me', [DeviceController::class, 'me']);
    Route::put('devices/display', [DeviceController::class, 'changeDisplay']); // Deprecated > v1.2.0

    Route::get('displays', [DisplayController::class, 'index']);
    Route::get('displays/{display}/data', [DisplayController::class, 'getData']);
    Route::get('displays/{display}/events', [DisplayController::class, 'getEvents']);
    Route::post('displays/{display}/book', [DisplayController::class, 'book']);
    Route::post('displays/{display}/events/{eventId}/check-in', [DisplayController::class, 'checkIn']);
    Route::post('displays/{display}/events/{eventId}/extend', [DisplayController::class, 'extend']);
    Route::delete('displays/{display}/events/{eventId}', [DisplayController::class, 'cancel']);

    Route::get('events', [EventController::class, 'index']); // Deprecated > v1.2.0

    // Display image serving for mobile app
    Route::get('displays/{display}/images/{type}', [DisplayController::class, 'serveImage']);
});

// Webhook endpoints, 300 requests per minute per IP; validation checks are not limited.
Route::middleware(['throttle:webhooks'])->group(function () {
    Route::post('webhook/outlook', [OutlookWebhookController::class, 'handleNotification']);
    Route::post('webhook/google', [GoogleWebhookController::class, 'handleNotification']);
});

// Instance management endpoints with rate limiting (60 requests per minute per IP)
Route::prefix('v1')->middleware(['throttle:60,1'])->group(function () {
    Route::post('/instances/activate', [InstanceController::class, 'activate']);
    Route::post('/instances/heartbeat', [InstanceController::class, 'heartbeat']);
    Route::post('/instances/validate', [InstanceController::class, 'validateInstance']);
});
