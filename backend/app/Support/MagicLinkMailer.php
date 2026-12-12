<?php

namespace App\Support;

use App\Models\User;
use App\Notifications\MagicLoginNotification;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * Sends a login link while the person waits on the form. The mail server is reached
 * inside the request, so a server that does not answer must not end in an error page:
 * one retry covers a short hiccup, after that the form says to try again.
 */
class MagicLinkMailer
{
    public const FAILED_MESSAGE = 'We could not send the e-mail right now. Please try again in a minute.';

    /**
     * Whether the link went out.
     */
    public static function send(User $user): bool
    {
        $loginUrl = MagicLoginLink::create($user);

        try {
            retry(2, function () use ($user, $loginUrl) {
                $user->notify(new MagicLoginNotification($loginUrl));
            }, 500, fn ($e) => $e instanceof TransportExceptionInterface);

            return true;
        } catch (TransportExceptionInterface $e) {
            // Still reported: a mail server that stays away needs someone to look at it.
            report($e);

            return false;
        }
    }
}
