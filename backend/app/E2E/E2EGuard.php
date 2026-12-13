<?php

namespace App\E2E;

use App\Models\Display;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/** Keeps the end-to-end fixture on its own displays and its own meetings. */
class E2EGuard
{
    public const PREFIX = 'E2E-';

    public static function display(string $id): Display
    {
        abort_unless(in_array($id, config('e2e.displays', []), true), 404);

        return Display::with('calendar')->findOrFail($id);
    }

    /**
     * Remembers the times of a meeting the fixture made, for a day. Exchange removes a room's copy
     * some time after the organiser's copy is gone, and shows it under the organiser's name, so
     * these times are how the room check recognises our own leftovers.
     */
    public static function rememberSlot(Display $display, Carbon $start, Carbon $end): void
    {
        $key = 'e2e:slots:'.$display->id;
        Cache::put($key, array_values(array_unique([...Cache::get($key, []), self::slot($start, $end)])), now()->addDay());
    }

    /** @return array<int, string> */
    public static function rememberedSlots(Display $display): array
    {
        return Cache::get('e2e:slots:'.$display->id, []);
    }

    public static function slot(Carbon $start, Carbon $end): string
    {
        return $start->getTimestamp().'-'.$end->getTimestamp();
    }

    public static function title(?string $title): string
    {
        abort_unless(is_string($title) && str_starts_with($title, self::PREFIX), 422, 'Only meetings titled '.self::PREFIX.'... may be touched.');

        return $title;
    }

    public static function isOurs(?array $event): bool
    {
        return $event !== null && str_starts_with((string) ($event['title'] ?? ''), self::PREFIX);
    }

    public static function gateway(Display $display): ProviderGateway
    {
        return match (true) {
            $display->calendar?->google_account_id !== null => app(GoogleGateway::class),
            $display->calendar?->outlook_account_id !== null => app(OutlookGateway::class),
            default => abort(422, 'The display has no Google or Outlook calendar.'),
        };
    }
}
