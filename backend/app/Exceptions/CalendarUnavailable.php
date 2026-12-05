<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * The provider says the display's calendar no longer exists, or the connected account can
 * no longer write to it (a 403 or 404). That is the customer's setup, not a fault in
 * Spacepad: the calendar has to be connected again.
 */
class CalendarUnavailable extends RuntimeException
{
    public static function from(Throwable $previous): self
    {
        return new self('The calendar of this room can no longer be reached. Ask your administrator to reconnect it in the Spacepad portal.', 422, $previous);
    }

    /**
     * Whether a provider error means the calendar is gone or out of reach.
     */
    public static function isCause(Throwable $e): bool
    {
        return in_array((int) $e->getCode(), [403, 404, 410], true);
    }
}
