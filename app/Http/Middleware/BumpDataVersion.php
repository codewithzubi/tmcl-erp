<?php

namespace App\Http\Middleware;

use App\Support\DataVersion;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * After a successful write, change the data version so other open screens
 * reload. Runs outside WrapWritesInTransaction (prepended to the group), so
 * the change is only announced after it was committed.
 */
class BumpDataVersion
{
    // Writes that change no data other screens show.
    private const IGNORED = [
        'api/login',
        'api/logout',
        'api/change-password',
        'api/event-logs',
        'api/event-logs/*',
        'api/sync/pull',
        'api/sync/blocks',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethodSafe()
            && $response->getStatusCode() < 400
            && ! $request->is(...self::IGNORED)) {
            DataVersion::bump();
        }

        return $response;
    }
}
