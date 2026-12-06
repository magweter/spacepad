<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the end-to-end fixture routes. Outside a local environment, or without a configured
 * secret, the routes answer 404 as if they did not exist. With a secret, the request must carry it.
 */
class E2ESecret
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('e2e.secret');

        if (! app()->environment('local') || $secret === '') {
            abort(404);
        }

        if (! hash_equals($secret, (string) $request->header('X-E2E-Secret'))) {
            abort(403);
        }

        return $next($request);
    }
}
