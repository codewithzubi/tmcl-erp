<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * 12 Dec 2026 — many lists in ONE request.
 *
 * After any change every screen reloads ~40 lists. On the factory server
 * (one request at a time) that was ~40 requests per PC per change, and a
 * Save or Approve clicked meanwhile waited behind all of them. The apps
 * now ask for them together: GET /bundle?paths=/suppliers,/genders,...
 *
 * Each path is answered exactly as if it had been asked on its own (same
 * route, same login, same middleware and permission checks) — only the
 * cost of starting the framework is paid once. Read-only: GET only.
 *
 * Answer: { "<path>": { "status": 200, "body": <that list's JSON> }, ... }
 */
class BundleController extends Controller
{
    private const MAX_PATHS = 60;

    public function __invoke(Request $request)
    {
        $paths = array_values(array_unique(array_filter(array_map(
            'trim',
            explode(',', (string) $request->query('paths', ''))
        ))));
        if ($paths === [] || count($paths) > self::MAX_PATHS) {
            return response()->json(['message' => 'Give 1 to '.self::MAX_PATHS.' paths.'], 422);
        }

        $router = app('router');
        $original = app('request');
        $parts = [];

        foreach ($paths as $path) {
            $key = json_encode($path, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            // A plain API list path only: no other host, no "..", not itself.
            if (! preg_match('#^/[a-z0-9\-/]+(\?[A-Za-z0-9_=&\-.%]*)?$#', $path)
                || str_contains($path, '..')
                || str_starts_with($path, '/bundle')) {
                $parts[] = $key.':{"status":400,"body":{"message":"This path cannot be read here."}}';

                continue;
            }

            $sub = Request::create('/api'.$path, 'GET', [], $request->cookies->all(), [], $request->server->all());
            try {
                $response = $router->dispatch($sub);
            } catch (\Throwable $e) {
                $response = app(ExceptionHandler::class)->render($sub, $e);
            }

            $content = $response->getContent();
            $isJson = str_contains((string) $response->headers->get('Content-Type'), 'json');
            $parts[] = $key.':{"status":'.$response->getStatusCode().',"body":'
                .($isJson && $content !== '' && $content !== false ? $content : 'null').'}';
        }

        // Later code in this request must see the real request again.
        app()->instance('request', $original);

        return new Response('{'.implode(',', $parts).'}', 200, ['Content-Type' => 'application/json']);
    }
}
