<?php

namespace App\Listeners;

use App\Models\User;
use App\Services\Analytics\Umami;
use Illuminate\Auth\Events\Login;

/**
 * A sign-in, with how: google, microsoft or a magic link. A session restored from the
 * remember-me cookie is not a sign-in and is left out.
 */
class TrackLoginInUmami
{
    public function handle(Login $event): void
    {
        $method = Umami::authMethod();

        if ($method === null || ! $event->user instanceof User) {
            return;
        }

        Umami::event('login', ['method' => $method], $event->user->getSelectedWorkspace(), $event->user);
    }
}
