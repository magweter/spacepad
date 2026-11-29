<?php

namespace App\Support;

use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * The version of the Spacepad app a tablet runs. The app sends it on every request in the
 * X-App-Version header (as in pubspec: 1.6.6+22); the device keeps the last one it reported.
 */
final class TabletAppVersion
{
    public const HEADER = 'X-App-Version';

    private const CACHE_KEY = 'tablet_app_latest_version';

    /** The version from the request, or null when it is missing or not a version. */
    public static function fromRequest(Request $request): ?string
    {
        $version = trim((string) $request->header(self::HEADER));

        return preg_match('/^\d+(\.\d+){0,3}(\+\d+)?$/', $version) && strlen($version) <= 32 ? $version : null;
    }

    /** Store the reported version on the device when it differs from the one it has. */
    public static function record(Device $device, Request $request): void
    {
        $version = self::fromRequest($request);

        if ($version !== null && $version !== $device->app_version) {
            $device->forceFill(['app_version' => $version])->save();
            Cache::forget(self::CACHE_KEY);
        }
    }

    /**
     * The newest app version: the configured one, otherwise the highest version any tablet has
     * reported. Null when neither is known.
     */
    public static function latest(): ?string
    {
        if ($configured = config('settings.tablet_app_latest_version')) {
            return (string) $configured;
        }

        return Cache::remember(self::CACHE_KEY, now()->addHour(), function () {
            return Device::query()->whereNotNull('app_version')->distinct()->pluck('app_version')
                ->sort(fn ($a, $b) => self::compare($a, $b))->last();
        });
    }

    /** Whether the version is older than the newest one. Unknown versions are not outdated. */
    public static function isOutdated(?string $version): bool
    {
        $latest = self::latest();

        return $version !== null && $latest !== null && self::compare($version, $latest) < 0;
    }

    /** Compares the version numbers (1.6.6), then the build numbers (+22). */
    public static function compare(string $a, string $b): int
    {
        [$versionA, $buildA] = array_pad(explode('+', $a, 2), 2, '0');
        [$versionB, $buildB] = array_pad(explode('+', $b, 2), 2, '0');

        return version_compare($versionA, $versionB) ?: ((int) $buildA <=> (int) $buildB);
    }

    /** The version without its build number, as people know it (1.6.6). */
    public static function label(?string $version): ?string
    {
        return $version === null ? null : explode('+', $version, 2)[0];
    }

    /** What a device row shows in the portal. */
    public static function forDevice(Device $device): array
    {
        return [
            'appVersion' => self::label($device->app_version),
            'updateAvailable' => self::isOutdated($device->app_version),
        ];
    }
}
