<?php

namespace App\E2E;

use App\Models\Display;
use Illuminate\Support\Facades\DB;

/**
 * Makes a display's calendar account unusable for failure flow F1 and puts it back exactly.
 * The raw (encrypted) columns are saved to a file outside the database first, so a run that dies
 * halfway can still be repaired by the next cleanup.
 */
class TokenSwitch
{
    private const COLUMNS = ['token', 'refresh_token', 'token_expires_at', 'status'];

    public static function break(Display $display): void
    {
        [$table, $id] = self::account($display);
        $path = config('e2e.token_backup');

        if (! file_exists($path)) {
            $raw = (array) DB::table($table)->where('id', $id)->first(self::COLUMNS);
            file_put_contents($path, json_encode(['table' => $table, 'id' => $id, 'columns' => $raw], JSON_PRETTY_PRINT));
        }

        DB::table($table)->where('id', $id)->update([
            'token' => encrypt('e2e-invalid', false),
            'refresh_token' => encrypt('e2e-invalid', false),
            'token_expires_at' => now()->subHour(),
        ]);
    }

    /** Puts the saved columns back. Returns false when there was nothing to restore. */
    public static function restore(): bool
    {
        $path = config('e2e.token_backup');
        if (! file_exists($path)) {
            return false;
        }

        $backup = json_decode(file_get_contents($path), true);
        DB::table($backup['table'])->where('id', $backup['id'])->update($backup['columns']);
        unlink($path);

        return true;
    }

    /** @return array{0: string, 1: string} table and id of the display's calendar account */
    private static function account(Display $display): array
    {
        $calendar = $display->calendar;

        return $calendar->google_account_id
            ? ['google_accounts', $calendar->google_account_id]
            : ['outlook_accounts', $calendar->outlook_account_id];
    }
}
