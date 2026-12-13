<?php

use App\Enums\FunnelStep;
use App\Models\Board;
use App\Models\Display;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Analytics\Umami;
use App\Services\Funnel;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use LemonSqueezy\Laravel\Events\SubscriptionPaymentSuccess;
use LemonSqueezy\Laravel\Subscription;

uses(RefreshDatabase::class);

/**
 * Umami runs next to GTM and independently of it: its own switch, two sites (the funnel,
 * shared with spacepad.io, and everyday use of the portal), milestones sent from the server,
 * and accounts known by a pseudonym only.
 */
beforeEach(function () {
    config()->set('settings.is_self_hosted', false);
    config()->set('googletagmanager.enabled', false);
    config()->set('services.umami.enabled', true);
    config()->set('services.umami.script_url', 'https://stats.example.com/s.js');
    config()->set('services.umami.website_id', 'funnel-site');
    config()->set('services.umami.app_website_id', 'app-site');
    Http::fake(['stats.example.com/*' => Http::response(['ok' => true])]);
});

/**
 * @return array{0: User, 1: Workspace}
 */
function umamiUser(): array
{
    $user = User::factory()->active()->create();

    return [$user, $user->primaryWorkspace()];
}

/**
 * The events Umami received, by name.
 *
 * @return array<int, array<string, mixed>>
 */
function umamiEvents(?string $name = null): array
{
    return Http::recorded()
        ->map(fn ($pair) => $pair[0])
        ->filter(fn (HttpRequest $request) => $request->url() === 'https://stats.example.com/api/send')
        ->map(fn (HttpRequest $request) => $request->data()['payload'])
        ->filter(fn ($payload) => $name === null || $payload['name'] === $name)
        ->values()
        ->all();
}

test('the register page belongs to the funnel site', function () {
    $this->get(route('register'))->assertInertia(fn (Assert $page) => $page
        ->where('analytics.page.site', 'funnel')
        ->where('analytics.page.path', '/register')
        ->where('analytics.sites.funnel', 'funnel-site')
        ->where('analytics.identity', null)
    );
});

test('everyday use of the portal goes to the app site, with ids taken out of the path', function () {
    [$user, $workspace] = umamiUser();
    $workspace->update(['is_unlimited' => true]);
    $display = Display::factory()->create(['workspace_id' => $workspace->id, 'user_id' => $user->id]);

    $this->actingAs($user)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->where('analytics.page.site', 'app')
        ->where('analytics.page.path', '/')
    );

    $this->get(route('displays.configure', $display))->assertInertia(fn (Assert $page) => $page
        ->where('analytics.page.path', '/displays/:display/configure')
    );
});

test('without an app site, everyday use is not tracked', function () {
    config()->set('services.umami.app_website_id', null);
    [$user] = umamiUser();

    $this->actingAs($user)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->where('analytics.page', null)
    );
});

test('a board on a wall is never tracked', function () {
    [$user, $workspace] = umamiUser();
    $workspace->update(['is_unlimited' => true]);
    $board = Board::factory()->create(['workspace_id' => $workspace->id, 'user_id' => $user->id]);

    $this->actingAs($user)->get(route('boards.show', $board))
        ->assertOk()
        ->assertDontSee('"site":"app"', false)
        ->assertDontSee('"site":"funnel"', false);
});

test('an account is known by a pseudonym, not by who it is', function () {
    [$user, $workspace] = umamiUser();

    $this->actingAs($user)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->where('analytics.identity.id', Umami::distinctId($workspace, $user))
        ->where('analytics.identity.data.plan', $workspace->billingStatus())
        ->missing('analytics.identity.data.email')
    );

    expect(Umami::distinctId($workspace))
        ->toHaveLength(20)
        ->not->toContain((string) $workspace->id)
        ->toBe(Umami::distinctId($workspace));
});

test('nothing is tracked while impersonating, switched off, or self-hosted', function () {
    [$user] = umamiUser();

    $this->actingAs($user)->withSession(['impersonating' => 1])->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('analytics', null));

    config()->set('services.umami.enabled', false);
    $this->flushSession()->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('analytics', null));

    config()->set('services.umami.enabled', true);
    config()->set('settings.is_self_hosted', true);
    expect(Umami::clientConfig())->toBeNull();

    Funnel::record(FunnelStep::DISPLAY_CREATED, $user->primaryWorkspace(), $user);
    expect(umamiEvents())->toBe([]);
});

test('umami and GTM switch on and off independently', function () {
    config()->set('googletagmanager.enabled', true);
    config()->set('googletagmanager.id', 'GTM-TEST123');
    config()->set('services.umami.enabled', false);

    $this->get(route('register'))
        ->assertSee('gtm.js', false)
        ->assertInertia(fn (Assert $page) => $page->where('analytics', null));

    config()->set('googletagmanager.enabled', false);
    config()->set('services.umami.enabled', true);

    $this->get(route('register'))
        ->assertDontSee('gtm.js', false)
        ->assertInertia(fn (Assert $page) => $page->where('analytics.page.site', 'funnel'));
});

test('every funnel step is sent to the funnel site, without anything that identifies someone', function () {
    [$user, $workspace] = umamiUser();

    Funnel::record(FunnelStep::JOIN_APPROVED, $workspace, $user, ['requester' => 42, 'step' => 'room']);

    $event = umamiEvents('join_approved')[0];

    expect($event['website'])->toBe('funnel-site')
        ->and($event['id'])->toBe(Umami::distinctId($workspace, $user))
        ->and($event['data'])->toHaveKey('step', 'room')
        ->and($event['data'])->toHaveKey('plan')
        ->and($event['data'])->not->toHaveKey('requester');
});

test('a signup by magic link is reported with its method', function () {
    $user = User::factory()->create(['email_verified_at' => null]);

    $this->actingAs($user)->get(route('onboarding'));

    expect(umamiEvents('signed_up')[0]['data'])->toHaveKey('method', 'email');
});

test('a sign-in reports how, and a session restored from the cookie does not count', function () {
    [$user] = umamiUser();

    app()->instance('request', Request::create('/auth/google/callback'));
    event(new Login('web', $user, false));

    app()->instance('request', Request::create('/'));
    event(new Login('web', $user, true));

    expect(umamiEvents('login'))->toHaveCount(1)
        ->and(umamiEvents('login')[0]['data'])->toHaveKey('method', 'google');
});

test('a payment carries its revenue', function () {
    [$user, $workspace] = umamiUser();

    event(new SubscriptionPaymentSuccess($workspace, new Subscription, [
        'data' => ['attributes' => ['total' => 9600, 'currency' => 'usd', 'billing_reason' => 'initial']],
    ]));

    expect(umamiEvents('payment')[0]['data'])
        ->toHaveKey('revenue', 96)
        ->toHaveKey('currency', 'USD')
        ->toHaveKey('billing_reason', 'initial');
});

test('the path keeps campaign parameters and the step of a page, nothing else', function () {
    Route::middleware('web')->get('/umami-test/{token}', fn () => Umami::path());

    $this->get('/umami-test/secret-token?utm_source=newsletter&step=rooms&email=someone@example.com')
        ->assertSee('/umami-test/:token?utm_source=newsletter&step=rooms', false)
        ->assertDontSee('secret-token')
        ->assertDontSee('someone');
});

test('an event without a browser goes out with a user agent Umami does not take for a bot', function () {
    [$user, $workspace] = umamiUser();

    $this->app->instance('request', Request::create('/webhooks/lemon-squeezy', 'POST'));
    Umami::event('payment', ['revenue' => 8], $workspace, $user);

    $sent = Http::recorded()->map(fn ($pair) => $pair[0])
        ->first(fn (HttpRequest $request) => $request->url() === 'https://stats.example.com/api/send');

    // The words isbot matches that a hand-written user agent is likely to contain.
    expect($sent->header('User-Agent')[0])->toBe(Umami::SERVER_USER_AGENT)
        ->and(Umami::SERVER_USER_AGENT)->not->toMatch('/server|bot|http|client|crawl|spider|headless|curl|guzzle/i');
});
