<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Rows from the Local Server must arrive byte-for-byte (no trimming, '' stays '').
        $middleware->trimStrings(except: [fn ($request) => $request->is('api/sync/receive')]);
        $middleware->convertEmptyStringsToNull(except: [fn ($request) => $request->is('api/sync/receive')]);
        // Both check SYNC_ROLE per request; with SYNC_ROLE=off they pass straight through.
        $middleware->appendToGroup('api', \App\Http\Middleware\MirrorReadOnly::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\WrapWritesInTransaction::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
