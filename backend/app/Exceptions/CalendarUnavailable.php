<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * The provider would not give us a display's meetings: an expired or revoked token, missing
 * permissions, an outage. Thrown instead of returning no meetings, because no meetings reads on
 * the tablet as a free room. Never cached, so the next request tries the calendar again.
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
}
