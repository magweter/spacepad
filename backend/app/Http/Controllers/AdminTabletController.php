<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ChecksAdminAccess;
use App\Models\Device;
use App\Support\AdminPage;
use App\Support\TabletAppVersion;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin: which app versions the paired tablets run, newest first. Tablets on an app from before
 * the version header count as "Not reported".
 */
class AdminTabletController extends Controller
{
    use ChecksAdminAccess;

    /** A tablet heard from within this many days counts as active. */
    private const ACTIVE_DAYS = 7;

    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            $this->checkAdminAccess();

            return $next($request);
        });
    }

    public function index(Request $request): Response
    {
        $devices = Device::query()->get(['id', 'workspace_id', 'app_version', 'last_activity_at']);
        $activeSince = now()->subDays(self::ACTIVE_DAYS);
        $latest = TabletAppVersion::latest();

        $versions = $devices->groupBy(fn (Device $d) => $d->app_version ?? '')
            ->map(fn (Collection $group, string $version) => [
                'version' => $version === '' ? null : $version,
                'label' => $version === '' ? 'Not reported' : TabletAppVersion::label($version),
                'build' => $version === '' ? null : (explode('+', $version, 2)[1] ?? null),
                'tablets' => $group->count(),
                'active' => $group->filter(fn (Device $d) => $d->last_activity_at?->gte($activeSince))->count(),
                'workspaces' => $group->pluck('workspace_id')->filter()->unique()->count(),
                'lastSeen' => $group->max('last_activity_at')?->diffForHumans(),
                'latest' => $version !== '' && $version === $latest,
            ])
            ->sort(function (array $a, array $b) {
                if ($a['version'] === null || $b['version'] === null) {
                    return $a['version'] === null ? 1 : -1;
                }

                return TabletAppVersion::compare($b['version'], $a['version']);
            })
            ->values();

        $active = $devices->filter(fn (Device $d) => $d->last_activity_at?->gte($activeSince));

        return Inertia::render('Admin/Tablets', [
            ...AdminPage::props($request),
            'versions' => $versions->all(),
            'summary' => [
                'tablets' => $devices->count(),
                'active' => $active->count(),
                'activeDays' => self::ACTIVE_DAYS,
                'latest' => TabletAppVersion::label($latest),
                'onLatest' => $active->filter(fn (Device $d) => $latest !== null && $d->app_version === $latest)->count(),
                'notReported' => $active->whereNull('app_version')->count(),
            ],
        ]);
    }
}
