<?php

namespace App\Providers;

use App\Models\Board;
use App\Models\Display;
use App\Models\Event as EventModel;
use App\Models\PersonalAccessToken;
use App\Models\Workspace;
use App\Observers\BoardObserver;
use App\Observers\DisplayObserver;
use App\Observers\EventObserver;
use App\Observers\WorkspaceObserver;
use App\Support\OutboundHttp;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;
use LemonSqueezy\Laravel\LemonSqueezy;
use Sentry\State\Scope;
use SocialiteProviders\Manager\SocialiteWasCalled;
use SocialiteProviders\Microsoft\Provider;

use function Sentry\configureScope;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Don't ignore migrations in test environment - tests need the tables
        if (config('settings.is_self_hosted') && ! app()->environment('testing')) {
            LemonSqueezy::ignoreMigrations();
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // Every call to another service gives up after a while instead of Laravel's 30 seconds
        // (see OutboundHttp). A call that sets its own timeout still wins.
        Http::globalOptions(OutboundHttp::defaults());

        // Tie errors to the signed-in user by id only (no e-mail or IP), so Sentry can tell
        // one person hitting several errors apart from several people hitting one.
        Event::listen(Authenticated::class, function (Authenticated $event) {
            configureScope(fn (Scope $scope) => $scope->setUser(['id' => (string) $event->user->getAuthIdentifier()]));
        });

        // Calendar webhooks, per sending IP. Microsoft checks a new subscription by calling
        // the webhook with a validationToken and fails the subscription ("NotificationURL is
        // invalid") if that call does not answer in time. Those checks come from the same IPs
        // as the notifications, so they must never be throttled.
        RateLimiter::for('webhooks', function (Request $request) {
            return $request->has('validationToken')
                ? Limit::none()
                : Limit::perMinute(300)->by($request->ip());
        });

        RateLimiter::for('public_tokens', function (Request $request) {
            return Limit::perMinute(60)->by($request->ip());
        });

        // Sending invitations is a mail-triggering action, so bound it per user.
        RateLimiter::for('workspace_invites', function (Request $request) {
            return Limit::perHour(20)->by($request->user()?->id ?: $request->ip());
        });

        // The invitation accept routes are public and carry a guessable-looking token.
        RateLimiter::for('invitations', function (Request $request) {
            return Limit::perMinute(20)->by($request->ip());
        });

        // Requesting a magic link is public, sends mail and creates a user row for an unknown
        // address, so bound it per client. Five a minute is plenty for a typo or two.
        RateLimiter::for('login', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip());
        });

        // The magic link package registers this limiter too, but without a key, which makes
        // its limit global: ten bad links from anywhere would lock everyone out. Per IP here.
        RateLimiter::for('magiclink', function (Request $request) {
            return Limit::perMinute(10)->by($request->ip());
        });

        // Device pairing takes a six digit code that lives for thirty minutes. Ten tries a
        // minute is generous for a person typing on a tablet and hopeless for a script
        // walking the code space.
        RateLimiter::for('device_pairing', function (Request $request) {
            return Limit::perMinute(10)->by($request->ip());
        });

        // The portal's timeline reads every room's calendar live for another day and changes
        // meetings at the provider. The tablets share those Graph and Google quotas, so bound it
        // per person and per workspace. Switching days by hand stays far below these numbers.
        RateLimiter::for('portal_schedule', function (Request $request) {
            $user = $request->user();

            return [
                Limit::perMinute(30)->by('schedule:user:'.($user?->id ?: $request->ip())),
                Limit::perMinute(120)->by('schedule:workspace:'.($user?->getSelectedWorkspace()?->id ?: $request->ip())),
            ];
        });

        EventModel::observe(EventObserver::class);

        // Billable usage is a column on the workspace, not a count. These two keep it true.
        Display::observe(DisplayObserver::class);
        Board::observe(BoardObserver::class);
        Workspace::observe(WorkspaceObserver::class);

        Event::listen(DiagnosingHealth::class, function () {
            DB::connection()->getPdo();
            Cache::put('health:probe', true, 10);
        });

        Event::listen(function (SocialiteWasCalled $event) {
            $event->extendSocialite('microsoft', Provider::class);
        });
    }
}
