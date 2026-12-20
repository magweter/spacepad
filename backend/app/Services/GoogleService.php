<?php

namespace App\Services;

use App\Enums\AccountStatus;
use App\Enums\GoogleBookingMethod;
use App\Enums\PermissionType;
use App\Exceptions\CalendarAccountMismatch;
use App\Exceptions\CalendarReauthRequired;
use App\Exceptions\CalendarUnavailable;
use App\Models\Calendar;
use App\Models\Display;
use App\Models\EventSubscription;
use App\Models\GoogleAccount;
use App\Models\Workspace;
use Exception;
use Google\Client;
use Google\Service\Calendar as GoogleCalendar;
use Google\Service\Calendar\Channel;
use Google\Service\Calendar\Event as GoogleEvent;
use Google\Service\Calendar\EventAttendee;
use Google\Service\Calendar\EventDateTime;
use Google\Service\Directory;
use Google\Service\Exception as GoogleServiceException;
use Google\Service\Oauth2;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;

class GoogleService
{
    /**
     * Seconds a call to Google may take. Events and the token refresh run inside a tablet's
     * request: without a limit a call that hung held it until nginx gave up after 99 seconds
     * and answered 504. A tablet now gets an error after 10 and tries again.
     */
    private const REQUEST_TIMEOUT = 10;

    private const CONNECT_TIMEOUT = 5;

    private Client $client;

    public function __construct()
    {
        $this->client = self::newClient();
        $this->client->setClientId(config('services.google.client_id'));
        $this->client->setClientSecret(config('services.google.client_secret'));
        $this->client->setRedirectUri(config('services.google.calendar_redirect'));
        $this->client->setAccessType('offline');
        // select_account: always show the account picker, so a user who is already
        // signed in to Google can still connect a different account.
        // consent: always return a refresh token.
        $this->client->setPrompt('select_account consent');
    }

    /**
     * Handle Google OAuth callback and store tokens in the database.
     *
     * @throws Exception
     */
    /**
     * Exchange the sign-in code and save the account. Signing in again ($reconnect) updates that
     * account and only accepts the same Google account. Otherwise the same Google account in the
     * same workspace is one account, whoever of its members connects it: it is updated, never
     * added a second time, and keeps its booking method unless a new one is given.
     *
     * @throws CalendarAccountMismatch
     */
    public function authenticateGoogleAccount(string $authCode, PermissionType $permissionType = PermissionType::READ, ?GoogleBookingMethod $bookingMethod = null, ?Workspace $workspace = null, ?GoogleAccount $reconnect = null): GoogleAccount
    {
        $accessToken = $this->client->fetchAccessTokenWithAuthCode($authCode);
        if (Arr::exists($accessToken, 'error')) {
            throw new Exception('Error authenticating with Google: '.Arr::get($accessToken, 'error'));
        }

        // Refuse an account whose calendar permission was unticked on the consent screen,
        // rather than saving one that fails as soon as its calendars are listed.
        if (isset($accessToken['scope']) && ! self::grantsCalendarScopes((string) $accessToken['scope'], $permissionType)) {
            throw CalendarReauthRequired::missingScopes();
        }

        $this->client->setAccessToken($accessToken['access_token']);

        // Get the authenticated user's profile and save tokens
        $googleService = new Oauth2($this->client);
        $googleUserInfo = $googleService->userinfo->get();

        // The workspace is passed in by the caller. Falling back to the session here would
        // silently produce a workspace-less account outside a request (queued job, CLI),
        // and such rows are invisible to every workspace-scoped query and policy.
        $workspaceId = ($workspace ?? auth()->user()->getSelectedWorkspace())?->id;

        if ($reconnect && $reconnect->google_id !== $googleUserInfo->id) {
            throw CalendarAccountMismatch::for($reconnect->email, $googleUserInfo->email);
        }

        $account = $reconnect ?? GoogleAccount::query()
            ->where('google_id', $googleUserInfo->id)
            ->where('workspace_id', $workspaceId)
            ->oldest()
            ->first();

        $account ??= new GoogleAccount(['user_id' => auth()->id(), 'workspace_id' => $workspaceId]);

        // Save the user's Google account and tokens in the database
        $account->fill([
            'google_id' => $googleUserInfo->id,
            'email' => $googleUserInfo->email,
            'name' => $googleUserInfo->name,
            'avatar' => $googleUserInfo->picture,
            'hosted_domain' => $googleUserInfo->hd,
            'token' => $accessToken['access_token'],
            'refresh_token' => $accessToken['refresh_token'] ?? null,
            'token_expires_at' => now()->addSeconds($accessToken['expires_in']),
            'status' => AccountStatus::CONNECTED,
            'permission_type' => $permissionType,
        ]);
        if ($bookingMethod !== null || ! $account->exists) {
            $account->booking_method = $bookingMethod;
        }
        $account->save();

        return $account;
    }

    /**
     * The calendar scopes a token needs for the permission asked for. The directory scope is
     * left out: an account without it simply has no rooms, its calendars still work.
     *
     * @return list<string>
     */
    public static function requiredCalendarScopes(PermissionType $permissionType): array
    {
        return $permissionType === PermissionType::WRITE
            ? [GoogleCalendar::CALENDAR_EVENTS, GoogleCalendar::CALENDAR_READONLY]
            : [GoogleCalendar::CALENDAR_EVENTS_READONLY, GoogleCalendar::CALENDAR_READONLY];
    }

    public static function grantsCalendarScopes(string $grantedScopes, PermissionType $permissionType): bool
    {
        $granted = preg_split('/\s+/', trim($grantedScopes)) ?: [];

        return array_diff(self::requiredCalendarScopes($permissionType), $granted) === [];
    }

    private static function isMissingScope(GoogleServiceException $e): bool
    {
        if ($e->getCode() !== 403) {
            return false;
        }

        return str_contains($e->getMessage(), 'ACCESS_TOKEN_SCOPE_INSUFFICIENT')
            || collect($e->getErrors() ?? [])->contains(fn ($error) => ($error['reason'] ?? null) === 'insufficientPermissions');
    }

    /**
     * Generate Google OAuth URL for authentication.
     */
    public function getAuthUrl(PermissionType $permissionType = PermissionType::READ, ?string $state = null): string
    {
        if ($state !== null) {
            $this->client->setState($state);
        }

        $scopes = [
            Oauth2::USERINFO_EMAIL,
            Oauth2::USERINFO_PROFILE,
            Directory::ADMIN_DIRECTORY_RESOURCE_CALENDAR_READONLY,
        ];

        $this->client->setScopes([...$scopes, ...self::requiredCalendarScopes($permissionType)]);

        return $this->client->createAuthUrl();
    }

    /**
     * A Calendar API client signed in as the account, refreshed when needed. Used by the
     * end-to-end fixture (App\E2E\GoogleGateway) for writes the product itself never makes.
     */
    public function calendarServiceFor(GoogleAccount $account): GoogleCalendar
    {
        $this->ensureAuthenticated($account);

        return new GoogleCalendar($this->client);
    }

    private function ensureAuthenticated(GoogleAccount $account): void
    {
        if ($account->status === AccountStatus::ERROR) {
            throw CalendarReauthRequired::revoked();
        }

        if (! $account->token) {
            throw new Exception('Google account has no token.');
        }

        // Set the access token for API requests
        $this->client->setAccessToken($account->token);

        // Refresh the token if expired. Decide on our own token_expires_at, not on
        // $client->isAccessTokenExpired(): the token is stored as a bare string, so the client never
        // learns when it was issued and reports it as expired every time, which cost a refresh round
        // trip (and a write) on every fetch.
        if (! $account->token_expires_at || now()->addMinute()->gte($account->token_expires_at)) {
            $this->refreshToken($account);
        }
    }

    private function refreshToken(GoogleAccount $account): void
    {
        $this->client->setAccessToken($account->token);

        $tokenData = $this->client->fetchAccessTokenWithRefreshToken($account->refresh_token);
        if (Arr::exists($tokenData, 'error')) {
            $error = Arr::get($tokenData, 'error');

            // Permanent failures — mark the account so subsequent requests skip the API call
            $permanentErrors = ['invalid_grant', 'invalid_client', 'unauthorized_client'];
            if (in_array($error, $permanentErrors, true)) {
                $account->update(['status' => AccountStatus::ERROR]);
            }

            // Revoked or expired at Google (password change, removed access, Workspace policy):
            // the person signs in again. The other two point at our OAuth client and are reported.
            if ($error === 'invalid_grant') {
                throw CalendarReauthRequired::revoked();
            }

            throw new Exception('Error authenticating with Google: '.$error);
        }

        $account->update([
            'token' => $tokenData['access_token'],
            'refresh_token' => $tokenData['refresh_token'] ?? $account->refresh_token,
            'token_expires_at' => now()->addSeconds($tokenData['expires_in']),
        ]);
    }

    public function fetchCalendars(GoogleAccount $account): array
    {
        $this->ensureAuthenticated($account);

        $service = new GoogleCalendar($this->client);

        try {
            $calendarList = $service->calendarList->listCalendarList();
        } catch (GoogleServiceException $e) {
            // Google's consent screen lets people untick the calendar permission: the account
            // connects, but has no right to list calendars until it signs in again.
            if (self::isMissingScope($e)) {
                throw CalendarReauthRequired::missingScopes();
            }

            throw $e;
        }

        return $calendarList->getItems();
    }

    public function fetchRooms(GoogleAccount $account): array
    {
        $this->ensureAuthenticated($account);

        $service = new Directory($this->client);
        $customerId = 'my_customer'; // Default customer ID for the current domain

        // A page holds at most 500 resources (100 by default): follow nextPageToken so a
        // domain with more rooms than one page sees all of them.
        $items = [];
        $pageToken = null;
        $page = 0;
        do {
            $results = $service->resources_calendars->listResourcesCalendars($customerId, array_filter([
                'maxResults' => 500,
                'pageToken' => $pageToken,
            ]));

            $items = array_merge($items, $results->getItems() ?? []);
            $pageToken = $results->getNextPageToken();
        } while ($pageToken && ++$page < 50);

        return $items;
    }

    /**
     * @throws Exception
     */
    public function fetchEvents(
        GoogleAccount $googleAccount,
        string $calendarId,
        Carbon $startDateTime,
        Carbon $endDateTime
    ): array {
        $this->ensureAuthenticated($googleAccount);

        $calendarService = new GoogleCalendar($this->client);

        // Page through all results — a single page caps at maxResults, so without following
        // nextPageToken a busy room would silently drop events beyond the first page.
        $items = [];
        $pageToken = null;
        $page = 0;
        do {
            $events = $calendarService->events->listEvents($calendarId, [
                'timeMin' => $startDateTime->toRfc3339String(),
                'timeMax' => $endDateTime->toRfc3339String(),
                'maxResults' => 250,
                'singleEvents' => true,
                'showDeleted' => false,
                'orderBy' => 'startTime',
                'pageToken' => $pageToken,
            ]);

            $items = array_merge($items, $events->getItems());
            $pageToken = $events->getNextPageToken();
        } while ($pageToken && ++$page < 20);

        return $items;
    }

    /**
     * Create an event in Google Calendar.
     *
     * @throws Exception
     */
    public function createEvent(
        GoogleAccount $googleAccount,
        Calendar $calendar,
        string $summary,
        Carbon $start,
        Carbon $end,
        ?string $description = null,
        array $attendees = []
    ): ?GoogleEvent {
        $event = new GoogleEvent;
        $event->setSummary($summary);
        if ($description !== null && $description !== '') {
            $event->setDescription($description);
        }

        $startDateTime = new EventDateTime;
        $startDateTime->setDateTime($start->toRfc3339String());
        $startDateTime->setTimeZone($start->timezone->getName());
        $event->setStart($startDateTime);

        $endDateTime = new EventDateTime;
        $endDateTime->setDateTime($end->toRfc3339String());
        $endDateTime->setTimeZone($end->timezone->getName());
        $event->setEnd($endDateTime);

        // Get booking method, defaulting to USER_ACCOUNT if null
        $bookingMethod = $googleAccount->booking_method ?? GoogleBookingMethod::USER_ACCOUNT;

        // For workspace accounts with room resources and service account booking method, write directly to room calendar
        if ($calendar->room && $googleAccount->isBusiness() &&
            $bookingMethod === GoogleBookingMethod::SERVICE_ACCOUNT &&
            $googleAccount->service_account_file_path) {
            return $this->createRoomEventWithServiceAccount($googleAccount, $calendar, $event);
        }

        // Fall back to user OAuth method (current account booking method or personal accounts)
        $this->ensureAuthenticated($googleAccount);
        $calendarService = new GoogleCalendar($this->client);

        $calendarId = $calendar->room ? 'primary' : $calendar->calendar_id;

        // Build attendee list: room resource (if applicable) + user-specified attendees
        $eventAttendees = [];
        if ($calendar->room) {
            $roomAttendee = new EventAttendee;
            $roomAttendee->setEmail($calendar->calendar_id);
            $eventAttendees[] = $roomAttendee;
        }
        foreach ($attendees as $email) {
            $attendee = new EventAttendee;
            $attendee->setEmail($email);
            $eventAttendees[] = $attendee;
        }
        if (! empty($eventAttendees)) {
            $event->setAttendees($eventAttendees);
        }

        try {
            $createdEvent = $calendarService->events->insert($calendarId, $event, [
                'sendUpdates' => ! empty($attendees) ? 'all' : 'none',
            ]);

            return $createdEvent;
        } catch (Exception $e) {
            if (CalendarUnavailable::isCause($e)) {
                throw CalendarUnavailable::because($e);
            }

            throw new Exception('Failed to create Google event: '.$e->getMessage());
        }
    }

    /**
     * Patch the end time of an existing Google Calendar event.
     */
    public function patchEventEndTime(
        GoogleAccount $googleAccount,
        Calendar $calendar,
        string $eventId,
        Carbon $newEnd
    ): void {
        $bookingMethod = $googleAccount->booking_method ?? GoogleBookingMethod::USER_ACCOUNT;

        $patch = new GoogleEvent;
        $endDateTime = new EventDateTime;
        $endDateTime->setDateTime($newEnd->toRfc3339String());
        $endDateTime->setTimeZone($newEnd->timezone->getName());
        $patch->setEnd($endDateTime);

        // For workspace accounts with room resources and service account booking method, patch directly on room calendar
        if ($calendar->room && $googleAccount->isBusiness() &&
            $bookingMethod === GoogleBookingMethod::SERVICE_ACCOUNT &&
            $googleAccount->service_account_file_path) {
            $client = $this->getServiceAccountClient($googleAccount);
            $calendarService = new GoogleCalendar($client);
            try {
                $calendarService->events->patch($calendar->calendar_id, $eventId, $patch, ['sendUpdates' => 'none']);
            } catch (Exception $e) {
                throw new Exception('Failed to update Google event end time: '.$e->getMessage());
            }

            return;
        }

        // Fall back to user OAuth method
        $this->ensureAuthenticated($googleAccount);
        $calendarService = new GoogleCalendar($this->client);

        $calendarId = $calendar->room ? 'primary' : $calendar->calendar_id;

        try {
            $calendarService->events->patch($calendarId, $eventId, $patch, ['sendUpdates' => 'none']);
        } catch (Exception $e) {
            throw new Exception('Failed to update Google event end time: '.$e->getMessage());
        }
    }

    /**
     * Delete an event from Google Calendar.
     *
     * @throws Exception
     */
    public function deleteEvent(
        GoogleAccount $googleAccount,
        Calendar $calendar,
        string $eventId
    ): void {
        // Get booking method, defaulting to USER_ACCOUNT if null
        $bookingMethod = $googleAccount->booking_method ?? GoogleBookingMethod::USER_ACCOUNT;

        // For workspace accounts with room resources and service account booking method, delete directly from room calendar
        if ($calendar->room && $googleAccount->isBusiness() &&
            $bookingMethod === GoogleBookingMethod::SERVICE_ACCOUNT &&
            $googleAccount->service_account_file_path) {
            $this->deleteRoomEventWithServiceAccount($googleAccount, $calendar, $eventId);

            return;
        }

        // Fall back to user OAuth method (current account booking method or personal accounts)
        $this->ensureAuthenticated($googleAccount);
        $calendarService = new GoogleCalendar($this->client);

        try {
            if ($calendar->room) {
                $this->deleteRoomEvent($calendarService, $calendar, $eventId);
            } else {
                $calendarService->events->delete($calendar->calendar_id, $eventId, [
                    'sendUpdates' => 'none',
                ]);
            }
        } catch (Exception $e) {
            throw new Exception('Failed to delete Google event: '.$e->getMessage());
        }
    }

    /**
     * Delete an event for a room resource.
     * For room resources, events are created on the user's primary calendar,
     * but the eventId we receive is from the room's calendar (from fetchEvents).
     *
     * @throws Exception
     */
    private function deleteRoomEvent(
        GoogleCalendar $calendarService,
        Calendar $calendar,
        string $eventId
    ): void {
        // Try deleting from primary calendar first (where we created it)
        try {
            $calendarService->events->delete('primary', $eventId, [
                'sendUpdates' => 'none',
            ]);
        } catch (Exception $e) {
            // If that fails, try deleting from the room calendar
            // The event might have a different ID on the room calendar
            $calendarService->events->delete($calendar->calendar_id, $eventId, [
                'sendUpdates' => 'none',
            ]);
        }
    }

    /**
     * Create a webhook subscription for Google Calendar events.
     *
     * @throws Exception
     */
    public function createEventSubscription(
        GoogleAccount $googleAccount,
        Display $display,
        string $calendarId
    ): ?EventSubscription {
        $this->ensureAuthenticated($googleAccount);

        $calendarService = new GoogleCalendar($this->client);

        try {
            $channel = new Channel;
            $channel->setId(str()->uuid());
            $channel->setType('web_hook');
            $channel->setAddress(config('services.google.webhook_url'));
            $channel->setExpiration(now()->addDays(3)->getTimestampMs());

            $response = $calendarService->events->watch($calendarId, $channel);

            if (! $response->getId()) {
                logger()->error('Creating Google subscription failed - no subscription ID returned', [
                    'response' => $response,
                ]);
                // This is likely a user error (invalid calendar, permissions, etc.)
                throw new Exception('Failed to create Google subscription: No subscription ID returned');
            }

            // Create the subscription record in the database
            $eventSubscription = EventSubscription::create([
                'subscription_id' => $response->getId(),
                'resource' => $calendarId,
                'expiration' => Carbon::createFromTimestampMs($response->getExpiration()),
                'notification_url' => config('services.google.webhook_url'),
                'display_id' => $display->id,
                'google_account_id' => $googleAccount->id,
            ]);

            logger()->info('Google subscription created', ['subscription_id' => $response->id ?? null]);

            return $eventSubscription;
        } catch (Exception $e) {
            // Re-throw if it's already a user error exception we just created
            if (str_contains($e->getMessage(), 'Failed to create Google subscription')) {
                throw $e;
            }

            // Check if this is a Google API exception with HTTP status code
            $statusCode = $e->getCode();
            $isUserError = $statusCode >= 400 && $statusCode < 500;

            // Check exception class name for Google API exceptions
            $exceptionClass = get_class($e);

            logger()->error('Error creating Google subscription', [
                'error' => $e->getMessage(),
                'calendarId' => $calendarId,
                'status_code' => $statusCode,
                'is_user_error' => $isUserError,
                'exception_type' => $exceptionClass,
            ]);

            // Throw exception for user errors (4xx) so the command can handle it
            // Return null for server errors (5xx) or connection errors to avoid marking display as error
            if ($isUserError) {
                throw new Exception("Failed to create Google subscription: HTTP {$statusCode} - ".$e->getMessage(), $statusCode, $e);
            }

            // For connection errors, timeouts, etc., don't throw - these are transient
            return null;
        }
    }

    /**
     * Drop a webhook subscription for Google Calendar events.
     *
     * Deliberately local-only: we never call channels.stop(). Google channels carry their own
     * expiration and lapse on their own, and the API docs treat stop() as an optional way to
     * end a channel early. Renewals only run once the subscription has already expired, so by
     * then Google has dropped the channel and stop() can only answer 404 — which is exactly
     * the noise this used to generate. A channel we outlive is harmless anyway:
     * GoogleWebhookController ignores notifications whose channel ID it doesn't recognise.
     */
    public function deleteEventSubscription(EventSubscription $eventSubscription): void
    {
        // Delete the subscription record from the database
        $eventSubscription->delete();

        // Log the deletion for debugging
        logger()->info('Google subscription deleted', ['subscriptionId' => $eventSubscription->id]);
    }

    /**
     * A Google client whose HTTP calls give up instead of waiting for ever. The base URI and
     * http_errors are what Google's own default client sets: without them relative API paths
     * have no host and an error answer throws inside Guzzle instead of reaching our handling.
     */
    private static function newClient(): Client
    {
        $client = new Client;
        $client->setHttpClient(new GuzzleClient([
            'base_uri' => $client->getConfig('base_path'),
            'http_errors' => false,
            'timeout' => self::REQUEST_TIMEOUT,
            'connect_timeout' => self::CONNECT_TIMEOUT,
        ]));

        return $client;
    }

    /**
     * Create a Google Calendar client authenticated with service account.
     *
     * @throws Exception
     */
    private function getServiceAccountClient(GoogleAccount $googleAccount): Client
    {
        if (! $googleAccount->service_account_file_path) {
            throw new Exception('Service account file path not set for Google account.');
        }

        if (! Storage::exists($googleAccount->service_account_file_path)) {
            throw new Exception('Service account file not found: '.$googleAccount->service_account_file_path);
        }

        // Read and decrypt the encrypted service account file
        $encryptedContent = Storage::get($googleAccount->service_account_file_path);
        $decryptedContent = Crypt::decryptString($encryptedContent);

        // Parse the JSON content
        $serviceAccountData = json_decode($decryptedContent, true);
        if (! $serviceAccountData) {
            throw new Exception('Invalid service account JSON file.');
        }

        $client = self::newClient();
        // setAuthConfig() can accept either a file path or an array
        // Using array avoids creating temporary files with sensitive data
        $client->setAuthConfig($serviceAccountData);

        $scopes = [
            GoogleCalendar::CALENDAR_READONLY,
            GoogleCalendar::CALENDAR_EVENTS,
        ];

        $client->setScopes($scopes);

        // For domain-wide delegation, impersonate the user who owns the Google account
        // This allows the service account to access resources on behalf of the user
        if ($googleAccount->email) {
            $client->setSubject($googleAccount->email);
        }

        return $client;
    }

    /**
     * Create an event directly on a room resource calendar using service account.
     * This allows booking rooms without using a user's calendar for workspace accounts.
     *
     * @throws Exception
     */
    private function createRoomEventWithServiceAccount(
        GoogleAccount $googleAccount,
        Calendar $calendar,
        GoogleEvent $event
    ): GoogleEvent {
        $client = $this->getServiceAccountClient($googleAccount);
        $calendarService = new GoogleCalendar($client);

        try {
            // With service account and proper permissions, we can write directly to room calendars
            $createdEvent = $calendarService->events->insert($calendar->calendar_id, $event, [
                'sendUpdates' => 'none',
            ]);

            return $createdEvent;
        } catch (Exception $e) {
            throw new Exception('Failed to create Google room event with service account: '.$e->getMessage());
        }
    }

    /**
     * Delete an event directly from a room resource calendar using service account.
     *
     * @throws Exception
     */
    private function deleteRoomEventWithServiceAccount(
        GoogleAccount $googleAccount,
        Calendar $calendar,
        string $eventId
    ): void {
        $client = $this->getServiceAccountClient($googleAccount);
        $calendarService = new GoogleCalendar($client);

        try {
            // With service account and proper permissions, we can delete directly from room calendars
            $calendarService->events->delete($calendar->calendar_id, $eventId, [
                'sendUpdates' => 'none',
            ]);
        } catch (Exception $e) {
            throw new Exception('Failed to delete Google room event with service account: '.$e->getMessage());
        }
    }
}
