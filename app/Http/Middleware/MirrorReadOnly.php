<?php

namespace App\Http\Middleware;

use App\Support\Sync\SyncRole;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Online mirror is view-only: data is entered on the factory Local Server
 * and arrives through /sync/receive. Only sign-in/out and the receive
 * endpoint may write; app event-log posts are accepted and dropped.
 */
class MirrorReadOnly
{
    public const MESSAGE = 'Online is view-only. Please enter data on the factory Local Server.';

    private const ALLOWED = ['api/login', 'api/logout', 'api/sync/receive'];

    public function handle(Request $request, Closure $next): Response
    {
        if (! SyncRole::isMirror() || $request->isMethodSafe()) {
            return $next($request);
        }

        $path = trim($request->path(), '/');
        if ($request->isMethod('POST') && in_array($path, self::ALLOWED, true)) {
            return $next($request);
        }
        if ($request->isMethod('POST') && $path === 'api/event-logs') {
            return response()->noContent();
        }

        return response()->json(['message' => self::MESSAGE], 403);
    }
}
