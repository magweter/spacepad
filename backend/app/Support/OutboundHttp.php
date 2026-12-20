<?php

namespace App\Support;

/**
 * Limits for every call this app makes to another service, so a service that does not answer
 * costs a few seconds instead of holding a request (or a worker) until something else gives up.
 *
 * Laravel's own default is 30 seconds, and clients built outside the Http facade (Guzzle,
 * Socialite, the CalDAV client) have none at all. A call that needs a tighter limit, such as
 * one a tablet waits on, sets its own.
 */
final class OutboundHttp
{
    /** Seconds a call may take in total. */
    public const TIMEOUT = 15;

    /** Seconds to set up the connection. */
    public const CONNECT_TIMEOUT = 5;

    /**
     * Guzzle request options, also what the Http facade sends when a call sets nothing itself.
     *
     * @return array{timeout: int, connect_timeout: int}
     */
    public static function defaults(): array
    {
        return [
            'timeout' => self::TIMEOUT,
            'connect_timeout' => self::CONNECT_TIMEOUT,
        ];
    }
}
