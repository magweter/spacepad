<?php

namespace App\Http\Controllers;

use App\Models\EventSubscription;
use App\Services\EventService;
use App\Services\GoogleService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class GoogleWebhookController extends Controller
{
    public function __construct(
        protected GoogleService $googleService,
        protected EventService $eventService,
    ) {}

    /**
     * Handle incoming notifications from Google Calendar API.
     */
    public function handleNotification(Request $request): Response
    {
        $subscriptionId = $request->header('X-Goog-Channel-ID');

        // Security: Require subscription ID header
        if (empty($subscriptionId)) {
            logger()->warning('Google webhook received without subscription ID', [
                'ip' => $request->ip(),
            ]);

            return response('Invalid request', 400);
        }

        logger()->info("Received Google webhook for channel $subscriptionId", [
            'ip' => $request->ip(),
        ]);

        // Find the corresponding subscription in the database
        // Security: Only process if subscription exists (prevents cache clearing attacks)
        $subscription = EventSubscription::with('display')
            ->where('subscription_id', $subscriptionId)
            ->first();

        if (! $subscription) {
            logger()->warning('Google webhook received for unknown subscription', [
                'subscriptionId' => $subscriptionId,
                'ip' => $request->ip(),
            ]);

            // Return 200 to prevent subscription enumeration, but don't process
            return response('Notification processed', 200);
        }

        // Google confirms a new channel with a "sync" message; nothing in the calendar changed.
        if ($request->header('X-Goog-Resource-State') === 'sync') {
            return response('Notification processed', 200);
        }

        $newSyncTimestamp = now();

        // Refetch in the background; tablets keep the events they have until then
        $this->eventService->refreshAfterWebhook($subscription->display);

        // Set new point to sync from
        $subscription->display->updateLastEventAt($newSyncTimestamp);

        return response('Notification processed', 200);
    }
}
