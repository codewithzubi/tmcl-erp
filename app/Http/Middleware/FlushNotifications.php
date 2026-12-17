<?php

namespace App\Http\Middleware;

use App\Support\Notify;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 15 Dec 2026 — writes the bell notifications collected during a request
 * (App\Support\Notify) once at its end, inside the request's transaction:
 * a failed request makes none, a bulk action makes one.
 */
class FlushNotifications
{
    public function handle(Request $request, Closure $next): Response
    {
        Notify::reset();
        $response = $next($request);

        if (! $request->isMethodSafe() && $response->getStatusCode() < 400) {
            Notify::flush();
        } else {
            Notify::reset();
        }

        return $response;
    }
}
