<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * The provider would not give us a display's meetings: an expired or revoked token, missing
 * permissions, an outage. Thrown instead of returning no meetings, because no meetings reads on
 * the tablet as a free room. Never cached, so the next request tries the calendar again.
 *
 * Also thrown when a booking finds the calendar gone or out of reach (isCause): that is the
 * customer's setup, not a fault in Spacepad, so it is answered without reporting it.
 */
class CalendarUnavailable extends RuntimeException
{
    public static function because(Throwable $previous): self
    {
        return new self('The calendar of this display could not be read.', 0, $previous);
    }

    /** The last read failed moments ago; the provider is not asked again yet. */
    public static function recently(): self
    {
        return new self('The calendar of this display could not be read.');
    }

    /**
     * Whether a provider error means the calendar is gone or out of reach (403, 404, 410).
     */
    public static function isCause(Throwable $e): bool
    {
        return in_array((int) $e->getCode(), [403, 404, 410], true);
    }
}
