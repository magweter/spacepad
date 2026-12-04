<?php

namespace App\E2E;

use App\Models\Display;

/** Keeps the end-to-end fixture on its own displays and its own meetings. */
class E2EGuard
{
    public const PREFIX = 'E2E-';

    public static function display(string $id): Display
    {
        abort_unless(in_array($id, config('e2e.displays', []), true), 404);

        return Display::with('calendar')->findOrFail($id);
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
