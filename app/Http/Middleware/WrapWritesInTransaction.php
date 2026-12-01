<?php

namespace App\Http\Middleware;

use App\Support\Sync\SyncGroup;
use App\Support\Sync\SyncRole;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * On the sync source, a write request and its outbox lines commit or roll
 * back together. Server errors (5xx) roll back too, because the router
 * turns exceptions into responses before they reach this layer. A 4xx is
 * kept, as today: validation fails before any write, and a controller that
 * logs then answers 422 (camera checksum Reject) keeps its log.
 */
class WrapWritesInTransaction
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! SyncRole::recordsChanges() || $request->isMethodSafe()) {
            return $next($request);
        }

        DB::beginTransaction();
        // Every outbox line of this request travels and applies as one group.
        SyncGroup::begin();
        try {
            $response = $next($request);
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        } finally {
            SyncGroup::end();
        }

        if ($response->getStatusCode() >= 500) {
            DB::rollBack();
        } else {
            DB::commit();
        }

        return $response;
    }
}
