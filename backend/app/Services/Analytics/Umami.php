<?php

namespace App\Services\Analytics;

use App\Enums\FunnelStep;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Umami web analytics: cookieless, self-hosted, separate from Google Tag Manager.
 *
 * Two sites. The funnel site is shared with spacepad.io, so a visit from the website to a
 * signup is one session; it gets the funnel pages and every milestone. The optional app site
 * gets everyday use of the portal, so product usage never inflates the acquisition numbers.
 *
 * Milestones are sent from the server, from Funnel::record and a few listeners, so ad
 * blockers do not drop them and steps that happen without a browser (a tablet pairing, a
 * payment) are counted too. When there is a browser behind the request, its IP address and
 * user agent go along, which puts the event in the same Umami session as the pages.
 *
 * Accounts are known to Umami by a pseudonym only: a keyed hash of the workspace. No names,
 * e-mail addresses or ids. Self-hosted installs never load or send anything.
 */
final class Umami
{
    /**
     * Properties that identify someone and never go to Umami, whatever adds them.
     */
    private const PRIVATE_KEYS = ['email', 'name', 'requester', 'workspace', 'workspace_id', 'user_id', 'token', 'ip'];

    /**
     * A browser user agent for events without a browser behind them (a webhook, the queue).
     * Umami drops requests whose user agent the isbot library matches, silently and with a
     * 200, and isbot matches words like "server", "bot", "http" or "client" anywhere in it.
     */
    public const SERVER_USER_AGENT = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Spacepad/1.0';

    public static function enabled(): bool
    {
        return (bool) config('services.umami.enabled')
            && ! config('settings.is_self_hosted')
            && filled(config('services.umami.script_url'))
            && filled(config('services.umami.website_id'));
    }

    /**
     * The pseudonym Umami knows an account by: the workspace when there is one, else the user.
     */
    public static function distinctId(?Workspace $workspace, ?User $user = null): ?string
    {
        $subject = $workspace ? 'workspace:'.$workspace->id : ($user ? 'user:'.$user->id : null);

        return $subject === null ? null : substr(hash_hmac('sha256', $subject, (string) config('app.key')), 0, 20);
    }

    /**
     * A milestone from our own funnel table, under the same name.
     *
     * @param  array<string, mixed>  $properties
     */
    public static function fromFunnel(FunnelStep $step, ?Workspace $workspace, ?User $user, array $properties = []): void
    {
        if ($step === FunnelStep::SIGNED_UP) {
            $properties['method'] = self::authMethod() ?? 'email';
        }

        self::event($step->value, $properties, $workspace, $user);
    }

    /**
     * Send an event to the funnel site.
     *
     * @param  array<string, mixed>  $data
     */
    public static function event(string $name, array $data = [], ?Workspace $workspace = null, ?User $user = null): void
    {
        if (! self::enabled()) {
            return;
        }

        $user ??= auth()->user();
        $workspace ??= $user?->getSelectedWorkspace();

        $payload = array_filter([
            'website' => config('services.umami.website_id'),
            'hostname' => parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'app.spacepad.io',
            'url' => self::browserRequest() ? self::path() : '/',
            'language' => self::browserRequest() ? request()->getPreferredLanguage() : null,
            'name' => $name,
            'data' => self::clean($data + self::context($workspace, $user)),
            'id' => self::distinctId($workspace, $user),
            'ip' => self::browserRequest() ? request()->ip() : null,
            'userAgent' => self::browserRequest() ? request()->userAgent() : null,
        ], fn ($value) => $value !== null && $value !== []);

        $userAgent = $payload['userAgent'] ?? self::SERVER_USER_AGENT;
        $send = fn () => rescue(fn () => Http::timeout(3)
            ->withUserAgent($userAgent)
            ->acceptJson()
            ->post(self::endpoint(), ['type' => 'event', 'payload' => $payload]), report: false);

        // In a web request, after the response has gone out: analytics never slows a page down.
        app()->runningInConsole() ? $send() : app()->terminating($send);
    }

    /**
     * What the browser needs: which site this page belongs to, its path with ids taken out,
     * and the pseudonym. Null when nothing may be tracked.
     *
     * @return array<string, mixed>|null
     */
    public static function clientConfig(): ?array
    {
        if (! self::enabled() || session('impersonating')) {
            return null;
        }

        $user = auth()->user();
        $workspace = $user?->getSelectedWorkspace();
        $kind = TrackedPages::kind(request()->route()?->getName(), $user !== null);
        $site = $kind === TrackedPages::APP && blank(config('services.umami.app_website_id')) ? null : $kind;

        return [
            'scriptUrl' => config('services.umami.script_url'),
            'sites' => [
                TrackedPages::FUNNEL => config('services.umami.website_id'),
                TrackedPages::APP => config('services.umami.app_website_id') ?: null,
            ],
            'page' => $site ? ['site' => $site, 'path' => self::path()] : null,
            'identity' => $user ? [
                'id' => self::distinctId($workspace, $user),
                'data' => self::clean(self::context($workspace, $user)),
            ] : null,
            'environment' => app()->environment(),
        ];
    }

    /**
     * Query parameters that name a screen rather than a record: the step of a multi-step
     * page (onboarding, a new display), so each step is its own page in Umami.
     */
    private const SCREEN_QUERY_KEYS = ['step'];

    /**
     * The path of the current page with route parameters as placeholders, so pages group
     * per screen instead of per record and tokens never leave the server. Campaign
     * parameters stay, for attribution, and so does the step of a multi-step page.
     */
    public static function path(): string
    {
        $route = request()->route();
        $path = $route ? '/'.ltrim(preg_replace('/\{(\w+)\??\}/', ':$1', $route->uri()), '/') : '/'.ltrim(request()->path(), '/');

        $kept = collect(request()->query())
            ->filter(fn ($value, $key) => is_string($key) && is_string($value)
                && (Str::startsWith($key, 'utm_') || in_array($key, self::SCREEN_QUERY_KEYS, true)))
            ->map(fn (string $value) => Str::limit($value, 40, ''))
            ->all();

        return $kept === [] ? $path : $path.'?'.http_build_query($kept);
    }

    /**
     * Who is behind an event, in terms Umami can group by.
     *
     * @return array<string, mixed>
     */
    private static function context(?Workspace $workspace, ?User $user): array
    {
        return [
            'usage_type' => $user?->usage_type?->value,
            'plan' => $workspace ? rescue(fn () => $workspace->billingStatus(), null, report: false) : null,
        ];
    }

    /**
     * Event data as Umami stores it: flat, scalar, nothing that identifies a person.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, scalar>
     */
    private static function clean(array $data): array
    {
        return collect($data)
            ->map(fn ($value) => $value instanceof \BackedEnum ? $value->value : $value)
            ->filter(fn ($value, $key) => is_string($key) && is_scalar($value) && ! in_array($key, self::PRIVATE_KEYS, true))
            ->all();
    }

    /**
     * How someone signs in on this request: google or microsoft on their callback, email on
     * a magic link, null anywhere else.
     */
    public static function authMethod(): ?string
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return null;
        }

        if (preg_match('#^auth/(google|microsoft)/callback$#', request()->path(), $match)) {
            return $match[1];
        }

        return Str::startsWith(request()->path(), trim((string) config('magiclink.url.validate_path', 'magiclink'), '/'))
            ? 'email'
            : null;
    }

    /**
     * A request from someone's browser, as opposed to the API (a tablet), a webhook or the
     * queue: only then do its IP address and user agent belong to the person.
     */
    private static function browserRequest(): bool
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return false;
        }

        return request()->hasSession() && request()->route() !== null;
    }

    private static function endpoint(): string
    {
        $url = parse_url((string) config('services.umami.script_url'));

        return ($url['scheme'] ?? 'https').'://'.($url['host'] ?? '').(isset($url['port']) ? ':'.$url['port'] : '').'/api/send';
    }
}
