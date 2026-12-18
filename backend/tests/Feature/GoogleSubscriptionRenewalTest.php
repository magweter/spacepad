<?php

use App\Enums\AccountStatus;
use App\Models\Calendar;
use App\Models\Display;
use App\Models\EventSubscription;
use App\Models\GoogleAccount;
use App\Services\GoogleService;
use App\Support\SubscriptionFailure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

it('drops a google subscription locally without calling the api', function () {
    $account = GoogleAccount::factory()->create(['status' => AccountStatus::CONNECTED]);
    $subscription = EventSubscription::factory()
        ->google($account)
        ->create([
            'display_id' => Display::factory(),
            'expiration' => now()->subMinutes(5),
        ]);

    // deleteEventSubscription takes no account and never authenticates, so there is no code
    // path left that can reach Google — the signature itself is the guarantee.
    app(GoogleService::class)->deleteEventSubscription($subscription);

    expect(EventSubscription::find($subscription->id))->toBeNull();
});

it('replaces an expired google subscription with a fresh one', function () {
    $account = GoogleAccount::factory()->create(['status' => AccountStatus::CONNECTED]);
    $calendar = Calendar::factory()->create([
        'google_account_id' => $account->id,
        'calendar_id' => 'room@example.com',
    ]);
    $display = Display::factory()->create(['calendar_id' => $calendar->id]);

    $expired = EventSubscription::factory()
        ->google($account)
        ->create([
            'display_id' => $display->id,
            'expiration' => now()->subMinutes(5),
        ]);

    $google = mock(GoogleService::class);
    $google->shouldReceive('deleteEventSubscription')
        ->once()
        ->with(Mockery::on(fn ($sub) => $sub->id === $expired->id));
    $google->shouldReceive('createEventSubscription')
        ->once()
        ->with(
            Mockery::on(fn ($acc) => $acc->id === $account->id),
            Mockery::on(fn ($d) => $d->id === $display->id),
            'room@example.com'
        )
        ->andReturn(EventSubscription::factory()->google($account)->make());

    app()->instance(GoogleService::class, $google);

    $this->artisan('app:renew-subscriptions')->assertExitCode(0);
});

it('does not renew a subscription that is still live', function () {
    $account = GoogleAccount::factory()->create(['status' => AccountStatus::CONNECTED]);
    $calendar = Calendar::factory()->create([
        'google_account_id' => $account->id,
        'calendar_id' => 'room@example.com',
    ]);
    $display = Display::factory()->create(['calendar_id' => $calendar->id]);

    EventSubscription::factory()
        ->google($account)
        ->create([
            'display_id' => $display->id,
            'expiration' => now()->addDay(),
        ]);

    $google = mock(GoogleService::class);
    $google->shouldNotReceive('deleteEventSubscription');
    $google->shouldNotReceive('createEventSubscription');

    app()->instance(GoogleService::class, $google);

    $this->artisan('app:renew-subscriptions')->assertExitCode(0);
});

/**
 * A placeholder waiting for a retry, for a display whose calendar is set up.
 */
function googleRetryPlaceholder(int $retryCount = 0): EventSubscription
{
    $account = GoogleAccount::factory()->create(['status' => AccountStatus::CONNECTED]);
    $calendar = Calendar::factory()->create([
        'google_account_id' => $account->id,
        'calendar_id' => 'gone@example.com',
    ]);
    $display = Display::factory()->create(['calendar_id' => $calendar->id]);

    return EventSubscription::factory()->google($account)->create([
        'subscription_id' => 'pending_'.$display->id,
        'display_id' => $display->id,
        'expiration' => null,
        'retry_count' => $retryCount,
        'next_retry_at' => now()->subMinute(),
    ]);
}

/**
 * SPACEPAD-3X: a calendar that no longer exists answered 404 on every retry, and each one
 * went to Sentry. It now waits a day between tries and is not reported.
 */
it('backs a retry off to a day and does not report it when the calendar is gone', function () {
    $placeholder = googleRetryPlaceholder();

    $google = mock(GoogleService::class);
    $google->shouldReceive('createEventSubscription')->once()
        ->andThrow(new Exception('Failed to create Google subscription: HTTP 404 - Not Found', 404));
    app()->instance(GoogleService::class, $google);
    $this->mock(ExceptionHandler::class)->shouldNotReceive('report');

    $this->artisan('app:renew-subscriptions')->assertExitCode(0);

    $placeholder->refresh();
    expect($placeholder->retry_count)->toBe(1)
        ->and(Carbon::parse($placeholder->next_retry_at)->isAfter(now()->addHours(23)))->toBeTrue();
});

it('reports a transient failure only once it keeps coming back', function () {
    $placeholder = googleRetryPlaceholder(retryCount: SubscriptionFailure::REPORT_AFTER_RETRIES - 1);

    $google = mock(GoogleService::class);
    $google->shouldReceive('createEventSubscription')->once()
        ->andThrow(new Exception('Failed to create Google subscription: HTTP 429 - Rate Limit Exceeded', 429));
    app()->instance(GoogleService::class, $google);
    $this->mock(ExceptionHandler::class)->shouldReceive('report')->once();

    $this->artisan('app:renew-subscriptions')->assertExitCode(0);

    expect($placeholder->refresh()->retry_count)->toBe(SubscriptionFailure::REPORT_AFTER_RETRIES);
});

it('sorts permanent and transient subscription failures', function (int $code, string $message, bool $permanent) {
    expect(SubscriptionFailure::isPermanent(new Exception($message, $code)))->toBe($permanent);
})->with([
    'google calendar gone' => [404, 'Failed to create Google subscription: HTTP 404 - Not Found', true],
    'outlook mailbox gone' => [404, "The requested user 'x@example.com' is invalid.", true],
    'outlook resource gone' => [400, "The value 'https://outlook.office365.com/api/v2.0/Users('x')/Events' of parameter 'Resource' is invalid.", true],
    'webhook not reachable' => [400, "Reason: The parameter 'NotificationURL' is invalid.", false],
    'rate limited' => [429, 'Too Many Requests', false],
    'server error' => [0, 'Connection timed out', false],
]);
