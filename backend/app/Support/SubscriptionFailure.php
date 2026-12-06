<?php

namespace App\Support;

use Throwable;

/**
 * Sorts a failed webhook subscription. A permanent failure comes from the customer's setup
 * (the calendar or mailbox is gone, the account lost access): retrying soon will not help
 * and it is not a fault in Spacepad. Anything else (a 5xx, a 429, Microsoft failing to
 * reach our webhook) is transient and retried on the usual schedule.
 */
class SubscriptionFailure
{
    /** A transient failure is reported once it has failed this many retries in a row. */
    public const REPORT_AFTER_RETRIES = 5;

    /** How long a permanently failing subscription waits before it is tried again. */
    public const PERMANENT_RETRY_HOURS = 24;

    public static function isPermanent(Throwable $e): bool
    {
        if (in_array((int) $e->getCode(), [403, 404, 410], true)) {
            return true;
        }

        $message = $e->getMessage();

        // Outlook answers 400 when the resource (a room or user) no longer exists.
        return (int) $e->getCode() === 400
            && str_contains($message, 'Resource')
            && str_contains($message, 'invalid')
            && ! str_contains($message, 'NotificationURL');
    }
}
