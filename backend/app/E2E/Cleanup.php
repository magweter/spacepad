<?php

namespace App\E2E;

use App\Http\Controllers\E2E\PortalFixtureController;
use App\Models\Device;
use App\Models\Display;
use App\Models\Event;
use Illuminate\Support\Facades\Artisan;
use Throwable;

/**
 * Leaves the stage and the test rooms as they were: tokens back, out of maintenance, settings
 * and pause state restored, E2E meetings deleted, test tablets unpaired. Safe to run any time,
 * also after a run that was killed halfway.
 */
class Cleanup
{
    /** @return array{tokenRestored: bool, wasDown: bool, deleted: int, errors: array<int, string>} */
    public static function run(): array
    {
        $result = ['tokenRestored' => TokenSwitch::restore(), 'wasDown' => app()->isDownForMaintenance(), 'deleted' => 0, 'errors' => []];

        if ($result['wasDown']) {
            Artisan::call('up');
        }

        foreach (config('e2e.displays', []) as $id) {
            $display = Display::with('calendar')->find($id);
            if (! $display) {
                $result['errors'][] = "Display {$id} does not exist.";

                continue;
            }

            PortalFixtureController::restore($display);
            PortalFixtureController::unpauseDisplay($display);
            Device::where('display_id', $display->id)->delete();
            Event::where('display_id', $display->id)->where('summary', 'like', E2EGuard::PREFIX.'%')->delete();

            try {
                $gateway = E2EGuard::gateway($display);
                foreach ($gateway->listOwn($display, now()->subDay(), now()->addDays(2)) as $event) {
                    if (E2EGuard::isOurs($event)) {
                        $gateway->delete($display, $event['id']);
                        $result['deleted']++;
                    }
                }
            } catch (Throwable $e) {
                $result['errors'][] = "{$display->name}: {$e->getMessage()}";
            }
        }

        return $result;
    }
}
