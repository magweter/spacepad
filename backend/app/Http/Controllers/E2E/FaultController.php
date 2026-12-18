<?php

namespace App\Http\Controllers\E2E;

use App\E2E\Cleanup;
use App\E2E\E2EGuard;
use App\E2E\TokenSwitch;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Artisan;

class FaultController extends Controller
{
    public function breakToken(string $display): JsonResponse
    {
        TokenSwitch::break(E2EGuard::display($display));

        return response()->json(['ok' => true]);
    }

    public function restoreToken(string $display): JsonResponse
    {
        E2EGuard::display($display);

        return response()->json(['restored' => TokenSwitch::restore()]);
    }

    public function maintenance(string $state): JsonResponse
    {
        Artisan::call($state === 'on' ? 'down' : 'up');

        return response()->json(['down' => app()->isDownForMaintenance()]);
    }

    public function cleanup(): JsonResponse
    {
        return response()->json(Cleanup::run());
    }
}
