<?php

namespace App\Http\Middleware;

use App\Support\Sync\SyncRole;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * On the sync source, a write request and its outbox lines commit or roll
 * back together. Error responses (4xx/5xx) roll back too, because the
 * router turns exceptions into responses before they reach this layer.
 */
class WrapWritesInTransaction
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! SyncRole::isSource() || $request->isMethodSafe()) {
            return $next($request);
        }

        DB::beginTransaction();
        try {
            $response = $next($request);
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        if ($response->getStatusCode() >= 400) {
            DB::rollBack();
        } else {
            DB::commit();
        }

        return $response;
    }
}
