<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Signing in again for one calendar account, with another account at the provider. The account
 * stays as it was; the person is told which account to sign in with.
 */
class CalendarAccountMismatch extends RuntimeException
{
    public static function for(string $expected, string $signedIn): self
    {
        return new self("You signed in as {$signedIn}. Sign in with {$expected} to reconnect this account.");
    }
}
