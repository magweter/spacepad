<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A booking that overlaps an event already in the room's calendar. Expected when two
 * people try the same slot; the tablet tells the person to pick another time.
 */
class BookingConflict extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Cannot book room: there are conflicting events during this time period', 409);
    }
}
