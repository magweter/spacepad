<?php

namespace App\Console\Commands;

use App\Enums\DisplayStatus;
use App\Models\Calendar;
use App\Models\Display;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Prepares the two displays the end-to-end release tests run on (scripts/e2e.sh), each on an
 * existing calendar of a connected account with write access, and writes the ids and the fixture
 * secret into the backend env file. Safe to run again: it reuses the displays and keeps the secret.
 */
class E2ESetup extends Command
{
    protected $signature = 'e2e:setup
        {--google-calendar= : Id of the calendars row (Google) for the E2E Google display}
        {--outlook-calendar= : Id of the calendars row (Outlook) for the E2E Outlook display}
        {--env-file= : The backend env file to write the E2E keys into}';

    protected $description = 'Create the displays for the end-to-end release tests and write their config';

    public function handle(): int
    {
        $envFile = (string) $this->option('env-file');
        if ($envFile === '') {
            $this->error('Pass --env-file.');

            return self::FAILURE;
        }

        $google = $this->calendar((string) $this->option('google-calendar'), 'google');
        $outlook = $this->calendar((string) $this->option('outlook-calendar'), 'outlook');
        if (! $google || ! $outlook) {
            return self::FAILURE;
        }

        $googleDisplay = $this->display('E2E Google', $google);
        $outlookDisplay = $this->display('E2E Outlook', $outlook);

        $existing = file_exists($envFile) ? (parse_ini_file($envFile, false, INI_SCANNER_RAW) ?: []) : [];

        $this->writeEnv($envFile, [
            'E2E_SECRET' => $existing['E2E_SECRET'] ?? Str::random(48),
            'E2E_DISPLAYS' => $googleDisplay->id.','.$outlookDisplay->id,
            'E2E_GOOGLE_DISPLAY' => $googleDisplay->id,
            'E2E_OUTLOOK_DISPLAY' => $outlookDisplay->id,
            'E2E_TOKEN_BACKUP' => dirname($envFile).'/e2e-token-backup.json',
        ]);

        $this->info("E2E Google: {$googleDisplay->id}");
        $this->info("E2E Outlook: {$outlookDisplay->id}");

        return self::SUCCESS;
    }

    private function calendar(string $id, string $provider): ?Calendar
    {
        $calendar = Calendar::find($id);
        $account = $provider === 'google' ? $calendar?->googleAccount : $calendar?->outlookAccount;

        if (! $calendar || ! $account) {
            $this->error("Calendar {$id} is not a {$provider} calendar.");

            return null;
        }

        if (! $account->workspace?->hasPro()) {
            $this->error("The workspace of the {$provider} account has no Pro; booking flows would fail for licence reasons.");

            return null;
        }

        return $calendar;
    }

    private function display(string $name, Calendar $calendar): Display
    {
        $account = $calendar->googleAccount ?? $calendar->outlookAccount;

        return Display::updateOrCreate(
            ['name' => $name, 'workspace_id' => $account->workspace_id],
            [
                'user_id' => $account->user_id,
                'display_name' => $name,
                'calendar_id' => $calendar->id,
                'status' => DisplayStatus::ACTIVE,
            ],
        );
    }

    /** @param array<string, string> $values */
    private function writeEnv(string $path, array $values): void
    {
        $lines = file_exists($path) ? preg_split('/\R/', rtrim(file_get_contents($path))) : [];
        $lines = array_values(array_filter($lines, function (string $line) use ($values) {
            $key = strtok($line, '=');

            return ! array_key_exists($key, $values);
        }));

        foreach ($values as $key => $value) {
            $lines[] = "{$key}={$value}";
        }

        file_put_contents($path, implode(PHP_EOL, $lines).PHP_EOL);
    }
}
