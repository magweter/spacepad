<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A calendar account that only works again once the person signs in with it again: the
 * provider revoked the sign-in, or the person left calendar permissions unticked on the
 * consent screen. This is the customer's to fix, not a fault to report.
 */
class CalendarReauthRequired extends RuntimeException
{
    public static function revoked(): self
    {
        return new self('Spacepad lost access to this Google account. Sign in again to reconnect it.');
    }

    public static function missingScopes(): self
    {
        return new self('Spacepad has no permission to read the calendars of this Google account. Sign in again and allow access to your calendars.');
    }
}
