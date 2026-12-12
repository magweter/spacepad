<?php

namespace App\Console\Commands;

use App\Enums\AccountStatus;
use App\Enums\DisplayStatus;
use App\Models\Display;
use App\Models\EventSubscription;
use App\Models\GoogleAccount;
use App\Models\OutlookAccount;
use App\Services\GoogleService;
use App\Services\OutlookService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class RenewEventSubscriptions extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:renew-subscriptions';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Extend or replace event subscriptions before they expire';

    /**
     * Outlook subscriptions are extended (PATCH) once they have less than this left. They live
     * about seven days, so this comes down to one call per display every six days.
     */
    private const OUTLOOK_RENEW_BEFORE_HOURS = 24;

    /**
     * Google channels cannot be extended, so a new one is opened next to the old one once the
     * old one has less than this left. Notifications from the old channel are ignored after.
     */
    private const GOOGLE_RENEW_BEFORE_HOURS = 6;

    /**
     * After a failed early Google renewal, wait this long before trying again. The old channel
     * still works meanwhile, and once it has expired the regular path takes over.
     */
    private const GOOGLE_RETRY_AFTER_MINUTES = 30;

    /**
     * Execute the console command.
     */
    public function handle(OutlookService $outlookService, GoogleService $googleService): void
    {
        // Handle subscriptions that have expired or are about to
        $expiredSubscriptions = EventSubscription::with(['display.calendar', 'display.calendar.room'])
            ->where(function ($query) {
                $query->whereHas('outlookAccount', function ($query) {
                    $query->where('status', AccountStatus::CONNECTED);
                })->orWhereHas('googleAccount', function ($query) {
                    $query->where('status', AccountStatus::CONNECTED);
                });
            })
            ->whereNotNull('expiration')
            ->where('expiration', '<=', now()->addHours(max(self::OUTLOOK_RENEW_BEFORE_HOURS, self::GOOGLE_RENEW_BEFORE_HOURS))->toAtomString())
            ->get();

        logger()->info('Renewing '.$expiredSubscriptions->count().' expiring subscriptions');
        foreach ($expiredSubscriptions as $expiredSubscription) {
            try {
                $display = $expiredSubscription->display;

                // Renew Outlook event subscription
                if ($expiredSubscription->outlookAccount) {
                    $this->renewOutlookEventSubscription($expiredSubscription->outlookAccount, $display, $expiredSubscription, $outlookService);
                }

                // Renew Google event subscription
                if ($expiredSubscription->googleAccount) {
                    $this->renewGoogleEventSubscription($expiredSubscription->googleAccount, $display, $expiredSubscription, $googleService);
                }
            } catch (\Throwable $e) {
                logger()->error('Unhandled error renewing event subscription', [
                    'subscription_id' => $expiredSubscription->id,
                    'display_id' => $expiredSubscription->display_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Handle subscriptions ready for retry (after failed creation)
        $retrySubscriptions = EventSubscription::with(['display.calendar', 'display.calendar.room'])
            ->where(function ($query) {
                $query->whereHas('outlookAccount', function ($query) {
                    $query->where('status', AccountStatus::CONNECTED);
                })->orWhereHas('googleAccount', function ($query) {
                    $query->where('status', AccountStatus::CONNECTED);
                });
            })
            ->readyForRetry()
            ->get();

        logger()->info('Retrying '.$retrySubscriptions->count().' failed subscriptions');
        $retrySuccessCount = 0;
        $retryFailCount = 0;

        foreach ($retrySubscriptions as $retrySubscription) {
            try {
                $display = $retrySubscription->display;

                // Retry Outlook event subscription
                if ($retrySubscription->outlookAccount) {
                    $this->retryOutlookEventSubscription($retrySubscription->outlookAccount, $display, $retrySubscription, $outlookService)
                        ? $retrySuccessCount++ : $retryFailCount++;
                }

                // Retry Google event subscription
                if ($retrySubscription->googleAccount) {
                    $this->retryGoogleEventSubscription($retrySubscription->googleAccount, $display, $retrySubscription, $googleService)
                        ? $retrySuccessCount++ : $retryFailCount++;
                }
            } catch (\Throwable $e) {
                logger()->error('Unhandled error retrying event subscription', [
                    'subscription_id' => $retrySubscription->id,
                    'display_id' => $retrySubscription->display_id,
                    'error' => $e->getMessage(),
                ]);
                $retryFailCount++;
            }
        }

        logger()->info('Retry phase complete', [
            'total' => $retrySubscriptions->count(),
            'success' => $retrySuccessCount,
            'failed' => $retryFailCount,
        ]);

        // Create new subscriptions for displays without any.
        // Only fetch displays that actually have a connected Outlook or Google account —
        // CalDAV-only and account-less displays cannot receive webhook subscriptions.
        $newDisplays = Display::with(['calendar.room', 'calendar.outlookAccount', 'calendar.googleAccount'])
            ->whereIn('status', [DisplayStatus::READY, DisplayStatus::ACTIVE])
            ->doesntHave('eventSubscriptions')
            ->whereHas('calendar', function ($query) {
                $query->where(function ($q) {
                    $q->whereHas('outlookAccount', fn ($q) => $q->where('status', AccountStatus::CONNECTED))
                        ->orWhereHas('googleAccount', fn ($q) => $q->where('status', AccountStatus::CONNECTED));
                });
            })
            ->get();

        logger()->info('Creating '.$newDisplays->count().' new subscriptions');
        $successCount = 0;
        $skipCount = 0;
        $failCount = 0;

        foreach ($newDisplays as $newDisplay) {
            try {
                $calendar = $newDisplay->calendar;

                // Skip if calendar is not loaded
                if (! $calendar) {
                    logger()->warning('Display has no calendar', ['display_id' => $newDisplay->id]);
                    $skipCount++;

                    continue;
                }

                // Create new Outlook event subscription
                if ($calendar->outlookAccount) {
                    $this->createOutlookEventSubscription($calendar->outlookAccount, $newDisplay, $outlookService);
                    $successCount++;
                }
                // Create new Google event subscription
                elseif ($calendar->googleAccount) {
                    $this->createGoogleEventSubscription($calendar->googleAccount, $newDisplay, $googleService);
                    $successCount++;
                }
                // Log if neither account type exists
                else {
                    logger()->warning('Calendar has no Outlook or Google account', [
                        'display_id' => $newDisplay->id,
                        'calendar_id' => $calendar->id,
                    ]);
                    $skipCount++;
                }
            } catch (\Exception $e) {
                // Catch any unexpected errors to prevent one failure from stopping the entire batch
                logger()->error('Unexpected error creating subscription for display', [
                    'display_id' => $newDisplay->id,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);
                report($e);
                $failCount++;
            }
        }

        logger()->info('Subscription creation complete', [
            'total' => $newDisplays->count(),
            'success' => $successCount,
            'skipped' => $skipCount,
            'failed' => $failCount,
        ]);
    }

    private function renewOutlookEventSubscription(OutlookAccount $outlookAccount, Display $display, EventSubscription $eventSubscription, OutlookService $outlookService): void
    {
        // Still live: extend it in place. Once it has expired Graph has dropped it, so only a
        // new one will do.
        if (Carbon::parse($eventSubscription->expiration)->isFuture()
            && $outlookService->renewEventSubscription($outlookAccount, $eventSubscription)) {
            return;
        }

        try {
            // useApi=true so Microsoft is also told to remove the subscription.
            // deleteEventSubscription does not check the HTTP response, so a 404
            // (subscription already expired on Microsoft's side) is silently ignored.
            // Without this, every renewal left an orphaned Microsoft subscription
            // that kept firing webhook notifications until its own expiry window passed.
            $outlookService->deleteEventSubscription($outlookAccount, $eventSubscription, true);
        } catch (\Exception $e) {
            // Token refresh or network failure — still clean up the DB record and
            // create a fresh subscription. The orphaned Microsoft subscription will
            // expire on its own within 3 hours.
            logger()->warning('Failed to delete expired Outlook subscription from Microsoft, continuing with renewal', [
                'display_id' => $display->id,
                'subscription_id' => $eventSubscription->id,
                'error' => $e->getMessage(),
            ]);
            $eventSubscription->delete();
        }

        $this->createOutlookEventSubscription($outlookAccount, $display, $outlookService);
    }

    private function renewGoogleEventSubscription(GoogleAccount $googleAccount, Display $display, EventSubscription $eventSubscription, GoogleService $googleService): void
    {
        $expiration = Carbon::parse($eventSubscription->expiration);

        if ($expiration->isAfter(now()->addHours(self::GOOGLE_RENEW_BEFORE_HOURS))) {
            return;
        }

        // Still live: open the new channel first and only then let go of the old one, so the
        // display is never without webhooks. On failure the old channel keeps working; try again
        // after a pause, and once it has expired the path below takes over.
        if ($expiration->isFuture()) {
            if (! Cache::add("subscription-renew-attempt:{$eventSubscription->id}", true, now()->addMinutes(self::GOOGLE_RETRY_AFTER_MINUTES))) {
                return;
            }

            $calendar = $display->calendar;
            if (! $calendar || $calendar->room || Str::contains($calendar->calendar_id, ['group.calendar.google.com', 'resource.calendar.google.com'])) {
                return;
            }

            try {
                $replacement = $googleService->createEventSubscription($googleAccount, $display, $calendar->calendar_id);
            } catch (\Exception $e) {
                $replacement = null;
                logger()->warning('Opening a replacement Google channel failed, keeping the current one', [
                    'display_id' => $display->id,
                    'subscription_id' => $eventSubscription->id,
                    'error' => $e->getMessage(),
                ]);
            }

            if ($replacement) {
                $googleService->deleteEventSubscription($eventSubscription);
            }

            return;
        }

        // Drops the local record only — the expired Google channel is already gone on their
        // side and needs no API call. See GoogleService::deleteEventSubscription.
        $googleService->deleteEventSubscription($eventSubscription);

        $this->createGoogleEventSubscription($googleAccount, $display, $googleService);
    }

    private function createOutlookEventSubscription(OutlookAccount $outlookAccount, Display $display, OutlookService $outlookService): void
    {
        $calendar = $display->calendar;

        if (! $calendar) {
            logger()->warning('Display has no calendar, skipping Outlook subscription creation', ['display_id' => $display->id]);

            return;
        }

        try {
            if ($calendar->room) {
                $eventSubscription = $outlookService->createEventSubscriptionByUser($outlookAccount, $display, $calendar->calendar_id);
            } else {
                $eventSubscription = $outlookService->createEventSubscriptionByCalendar($outlookAccount, $display, $calendar->calendar_id);
            }

            // If subscription was created successfully, ensure retry tracking is reset
            if ($eventSubscription) {
                $eventSubscription->resetRetry();
            }
        } catch (\Exception $e) {
            // Try to create a placeholder subscription record for retry tracking
            try {
                $subscription = EventSubscription::create([
                    'subscription_id' => 'pending_'.$display->id.'_'.now()->timestamp,
                    'resource' => $calendar->room ? "/users/{$calendar->calendar_id}/calendar/events" : "/me/calendars/{$calendar->calendar_id}/events",
                    'expiration' => null,
                    'notification_url' => config('services.azure_ad.webhook_url'),
                    'display_id' => $display->id,
                    'outlook_account_id' => $outlookAccount->id,
                    'retry_count' => 0,
                    'next_retry_at' => now()->addMinute(), // Retry in 1 minute
                ]);

                logger()->warning('Failed to create Outlook subscription, scheduled for retry', [
                    'display_id' => $display->id,
                    'error' => $e->getMessage(),
                    'next_retry' => $subscription->next_retry_at,
                ]);
            } catch (\Exception $dbError) {
                // If we can't even create the placeholder, log the error
                logger()->error('Failed to create Outlook subscription AND placeholder record', [
                    'display_id' => $display->id,
                    'subscription_error' => $e->getMessage(),
                    'database_error' => $dbError->getMessage(),
                ]);
            }

            // Don't mark account or display as ERROR - let retries handle it
            report('Error creating Outlook subscription for display '.$display->id.': '.$e->getMessage());
        }
    }

    private function createGoogleEventSubscription(GoogleAccount $googleAccount, Display $display, GoogleService $googleService): void
    {
        $calendar = $display->calendar;

        if (! $calendar) {
            logger()->warning('Display has no calendar, skipping Google subscription creation', ['display_id' => $display->id]);

            return;
        }

        try {
            // Prevent resources and groups from creating a push notification, as it is not supported by Google (pushNotSupportedForRequestedResource)
            if ($calendar->room || Str::contains($calendar->calendar_id, ['group.calendar.google.com', 'resource.calendar.google.com'])) {
                return;
            }

            $eventSubscription = $googleService->createEventSubscription($googleAccount, $display, $calendar->calendar_id);

            // If subscription was created successfully, ensure retry tracking is reset
            if ($eventSubscription) {
                $eventSubscription->resetRetry();
            }
        } catch (\Exception $e) {
            // Try to create a placeholder subscription record for retry tracking
            try {
                $subscription = EventSubscription::create([
                    'subscription_id' => 'pending_'.$display->id.'_'.now()->timestamp,
                    'resource' => $calendar->calendar_id,
                    'expiration' => null,
                    'notification_url' => config('services.google.webhook_url'),
                    'display_id' => $display->id,
                    'google_account_id' => $googleAccount->id,
                    'retry_count' => 0,
                    'next_retry_at' => now()->addMinute(),
                ]);

                logger()->warning('Failed to create Google subscription, scheduled for retry', [
                    'display_id' => $display->id,
                    'error' => $e->getMessage(),
                    'next_retry' => $subscription->next_retry_at,
                ]);
            } catch (\Exception $dbError) {
                // If we can't even create the placeholder, log the error
                logger()->error('Failed to create Google subscription AND placeholder record', [
                    'display_id' => $display->id,
                    'subscription_error' => $e->getMessage(),
                    'database_error' => $dbError->getMessage(),
                ]);
            }

            // Don't mark account or display as ERROR - let retries handle it
            report('Error creating Google subscription for display '.$display->id.': '.$e->getMessage());
        }
    }

    /**
     * Retry creating an Outlook event subscription.
     */
    private function retryOutlookEventSubscription(
        OutlookAccount $outlookAccount,
        Display $display,
        EventSubscription $subscription,
        OutlookService $outlookService
    ): bool {
        $calendar = $display->calendar;

        if (! $calendar) {
            logger()->warning('Display has no calendar, deleting orphan Outlook subscription', ['display_id' => $display->id]);
            $subscription->delete();

            return false;
        }

        $retryCount = $subscription->retry_count;

        try {
            // Attempt to create the actual subscription
            if ($calendar->room) {
                $newSubscription = $outlookService->createEventSubscriptionByUser($outlookAccount, $display, $calendar->calendar_id);
            } else {
                $newSubscription = $outlookService->createEventSubscriptionByCalendar($outlookAccount, $display, $calendar->calendar_id);
            }

            // If successful, delete the placeholder
            if ($newSubscription) {
                $subscription->delete();

                logger()->info('Successfully created Outlook subscription after retry', [
                    'display_id' => $display->id,
                    'retry_count' => $retryCount + 1,
                ]);

                return true;
            }

            // Service returned null without throwing — treat as retryable failure
            $subscription->incrementRetry();

            logger()->warning('Outlook subscription retry returned null, will retry again', [
                'display_id' => $display->id,
                'retry_count' => $subscription->retry_count,
                'next_retry' => $subscription->next_retry_at,
            ]);
        } catch (\Exception $e) {
            // Increment retry and reschedule (will keep trying every 60 minutes indefinitely)
            $subscription->incrementRetry();

            logger()->warning('Outlook subscription retry failed, will retry again', [
                'display_id' => $display->id,
                'retry_count' => $subscription->retry_count,
                'next_retry' => $subscription->next_retry_at,
                'error' => $e->getMessage(),
            ]);
        }

        return false;
    }

    /**
     * Retry creating a Google event subscription.
     */
    private function retryGoogleEventSubscription(
        GoogleAccount $googleAccount,
        Display $display,
        EventSubscription $subscription,
        GoogleService $googleService
    ): bool {
        $calendar = $display->calendar;

        if (! $calendar) {
            logger()->warning('Display has no calendar, deleting orphan Google subscription', ['display_id' => $display->id]);
            $subscription->delete();

            return false;
        }

        $retryCount = $subscription->retry_count;

        try {
            // Attempt to create the actual subscription
            $newSubscription = $googleService->createEventSubscription($googleAccount, $display, $calendar->calendar_id);

            // If successful, delete the placeholder
            if ($newSubscription) {
                $subscription->delete();

                logger()->info('Successfully created Google subscription after retry', [
                    'display_id' => $display->id,
                    'retry_count' => $retryCount + 1,
                ]);

                return true;
            }

            // Service returned null without throwing — treat as retryable failure
            $subscription->incrementRetry();

            logger()->warning('Google subscription retry returned null, will retry again', [
                'display_id' => $display->id,
                'retry_count' => $subscription->retry_count,
                'next_retry' => $subscription->next_retry_at,
            ]);
        } catch (\Exception $e) {
            // Increment retry and reschedule (will keep trying every 60 minutes indefinitely)
            $subscription->incrementRetry();

            logger()->error('Google subscription retry failed, will retry again', [
                'display_id' => $display->id,
                'retry_count' => $subscription->retry_count,
                'next_retry' => $subscription->next_retry_at,
                'error' => $e->getMessage(),
            ]);

            // Report to Sentry for tracking
            report($e);
        }

        return false;
    }
}
