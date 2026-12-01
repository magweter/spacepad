<?php

namespace App\Http\Middleware;

use App\Models\Device;
use App\Models\User;
use App\Support\TabletAppVersion;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class UpdateLastActivity
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (auth()->check()) {
            /** @var Device|User $user */
            $user = auth()->user();
            $user->updateLastActivity();

            // Tablets send their app version on every request; it is only written when it changed.
            if ($user instanceof Device) {
                TabletAppVersion::record($user, $request);
            }
        }

        return $next($request);
    }
}
